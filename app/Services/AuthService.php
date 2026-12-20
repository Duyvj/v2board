<?php

namespace App\Services;

use App\Utils\CacheKey;
use App\Utils\Helper;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;

class AuthService
{
    private $user;

    public function __construct(User $user)
    {
        $this->user = $user;
    }

    public function generateAuthData(Request $request)
    {
        return DB::transaction(function () use ($request) {
            // Both clients update the same cached session list. Serialize on the
            // account row even for a web login or the very first enrolment.
            $user = User::lockForUpdate()->find($this->user->id);
            if (!$user || $user->banned || $user->password !== $this->user->password) {
                abort(403, __('Incorrect email or password'));
            }
            // An unredeemed purchase link dies with its source session, including
            // when an administrator removes the phone while its browser is opening.
            $source = $request->attributes->get('quick_login_session');
            if ($source !== null && !self::session($user->id, $source)) abort(500, __('Token error'));
            $adminLogin = $request->routeIs('v2board.admin.login');
            if ($adminLogin && (!$user->is_admin || $request->hasHeader('X-HWID'))) {
                DeviceService::fail(403, 'ADMIN_LOGIN_REQUIRED', 'Tài khoản này không có quyền quản trị.');
            }
            $details = [];
            $device = null;
            if (config('app.device_mode') && $request->hasHeader('X-HWID')) {
                $devices = new DeviceService($user);
                $device = $devices->bind($request);
                $details = $devices->details();
            }
            $user->last_login_at = time();
            $user->saveOrFail();
            return $details + $this->issueSession($request, $user, $device, $adminLogin);
        });
    }

    private function issueSession(Request $request, User $user, ?UserDevice $device, bool $adminLogin): array
    {
        $guid = Helper::guid();
        $claims = ['id' => $user->id, 'session' => $guid];
        if ($device) $claims['device_id'] = $device->id;
        $authData = JWT::encode($claims, config('app.key'), 'HS256');
        if (!self::addSession($user->id, $guid, [
            'ip' => $request->ip(),
            'login_at' => time(),
            'ua' => $request->userAgent(),
            'device_id' => $device->id ?? null,
            'admin_session' => $adminLogin,
        ])) {
            abort(503, 'Không thể tạo phiên đăng nhập. Vui lòng thử lại.');
        }
        $result = ['is_admin' => config('app.device_mode') ? (int)$adminLogin : $user->is_admin, 'auth_data' => $authData];
        if (!config('app.device_mode')) $result['token'] = $user->token;
        return $result;
    }

    public static function authenticate(Request $request)
    {
        $jwt = $request->bearerToken() ?? $request->header('authorization') ?? $request->input('auth_data');
        if (!is_string($jwt) || $jwt === '') return false;
        try {
            $data = (array)JWT::decode($jwt, new Key(config('app.key'), 'HS256'));
        } catch (\Exception $e) {
            return false;
        }
        if (!isset($data['id'], $data['session'])) return false;
        $session = self::session($data['id'], $data['session']);
        if (!$session) return false;
        $user = User::find($data['id']);
        if (!$user || $user->banned) return false;
        if (isset($data['device_id'])) {
            if (!config('app.device_mode')) return false;
            (new DeviceService($user))->verify($request, $data['device_id']);
        }
        $request->attributes->set('session_id', $data['session']);
        $identity = $user->only(['id', 'email', 'is_admin', 'is_staff']);
        // A customer login, an old token or a one-time purchase link must never
        // gain admin permissions, even when the same account owns both sessions.
        if (config('app.device_mode') && (empty($session['admin_session']) || isset($data['device_id']))) {
            $identity['is_admin'] = 0;
        }
        return $identity;
    }

    private static function session($userId, $session): ?array
    {
        $sessions = (array)Cache::get(CacheKey::get("USER_SESSIONS", $userId), []);
        return $sessions[$session] ?? null;
    }

    private static function addSession($userId, $guid, $meta)
    {
        $cacheKey = CacheKey::get("USER_SESSIONS", $userId);
        $sessions = (array)Cache::get($cacheKey, []);
        $sessions[$guid] = $meta;
        return Cache::put($cacheKey, $sessions);
    }

    public function getSessions(bool $customerView = false)
    {
        $sessions = (array)Cache::get(CacheKey::get("USER_SESSIONS", $this->user->id), []);
        foreach ($sessions as $id => $meta) {
            if ($customerView && self::isProtectedSession($meta)) {
                unset($sessions[$id]);
                continue;
            }
            unset($sessions[$id]['auth_data'], $sessions[$id]['device_id'], $sessions[$id]['admin_session']);
        }
        return $sessions;
    }

    public function resetSecurity(): bool
    {
        return DB::transaction(function () {
            $user = User::lockForUpdate()->findOrFail($this->user->id);
            $user->token = Helper::guid();
            $user->uuid = Helper::guid(true);
            if (!$user->save()) return false;
            $this->user->setRawAttributes($user->getAttributes(), true);
            if (config('app.device_mode')) {
                UserDevice::boundTo($this->user->id)->update([
                    'slot' => null, 'name' => null, 'hwid_hash' => null, 'uuid' => null,
                ]);
                $this->removeDeviceSessions();
            }
            return true;
        });
    }

    // Both callers hold the account lock while revoking the device UUID.
    public function removeDeviceSessions(?int $deviceId = null): void
    {
        $key = CacheKey::get('USER_SESSIONS', $this->user->id);
        $sessions = (array)Cache::get($key, []);
        foreach ($sessions as $id => $meta) {
            if (isset($meta['device_id']) && ($deviceId === null || $meta['device_id'] === $deviceId)) {
                unset($sessions[$id]);
            }
        }
        if (!Cache::put($key, $sessions)) abort(503, 'Không thể cập nhật phiên đăng nhập.');
    }

    private static function isProtectedSession(array $meta): bool
    {
        return config('app.device_mode') && (isset($meta['device_id']) || !empty($meta['admin_session']));
    }

    public function removeSession($sessionId, bool $customerView = false)
    {
        if (!is_string($sessionId) || $sessionId === '') return false;
        return DB::transaction(function () use ($sessionId, $customerView) {
            User::lockForUpdate()->findOrFail($this->user->id);
            $cacheKey = CacheKey::get('USER_SESSIONS', $this->user->id);
            $sessions = (array)Cache::get($cacheKey, []);
            if ($customerView && self::isProtectedSession($sessions[$sessionId] ?? [])) {
                DeviceService::adminRequired();
            }
            unset($sessions[$sessionId]);
            return Cache::put($cacheKey, $sessions);
        });
    }

    public function removeAllSession()
    {
        return DB::transaction(function () {
            User::lockForUpdate()->findOrFail($this->user->id);
            $cacheKey = CacheKey::get('USER_SESSIONS', $this->user->id);
            foreach ((array)Cache::get($cacheKey, []) as $meta) {
                if (isset($meta['auth_data'])) Cache::forget($meta['auth_data']);
            }
            return Cache::forget($cacheKey);
        });
    }
}
