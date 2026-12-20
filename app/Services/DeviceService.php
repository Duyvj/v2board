<?php

namespace App\Services;

use App\Models\Plan;
use App\Models\User;
use App\Models\UserDevice;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Ramsey\Uuid\Uuid;

class DeviceService
{
    private $user;
    private $plan;
    private $device;

    public function __construct(User $user)
    {
        $this->user = $user;
        $this->plan = $user->plan_id ? Plan::find($user->plan_id) : null;
    }

    public static function hwid(Request $request): string
    {
        $values = $request->headers->all('x-hwid');
        // Opaque, case-sensitive ID. A comma can indicate coalesced duplicate headers.
        if (count($values) !== 1 || !preg_match('/\A[\x21-\x2b\x2d-\x7e]{1,255}\z/', $values[0])) {
            self::fail(422, 'INVALID_HWID', 'Thiếu hoặc sai mã thiết bị X-HWID.');
        }
        return $values[0];
    }

    private function fingerprint(Request $request): string
    {
        return hash_hmac('sha256', $this->user->id . ':' . self::hwid($request), config('app.key'));
    }

    public function limit(): ?int
    {
        return self::limitFor($this->user, $this->plan);
    }

    // The admin table already has the plans for an entire page of users.
    public static function limitFor(User $user, ?Plan $plan): ?int
    {
        if (!$plan) return 1;
        $limit = (int)($user->device_limit ?? $plan->device_limit);
        return $limit > 0 ? $limit : null;
    }

    private function checkSlot(int $slot): void
    {
        $limit = $this->limit();
        if ($limit !== null && $slot > $limit) {
            self::fail(403, 'DEVICE_LIMIT_EXCEEDED', "Tài khoản đã vượt quá giới hạn {$limit} thiết bị. Vui lòng liên hệ quản trị viên nếu cần đổi máy.", [
                'device_limit' => $limit,
                'device_count' => UserDevice::boundTo($this->user->id)->count(),
            ]);
        }
    }

    // The caller holds a FOR UPDATE lock on the account until session creation finishes.
    public function bind(Request $request): UserDevice
    {
        $hash = $this->fingerprint($request);
        $devices = UserDevice::boundTo($this->user->id);
        $device = (clone $devices)->where('hwid_hash', $hash)->first();
        if ($device) {
            $this->checkSlot($device->slot);
            // A login refreshes activity but cannot rename an enrolled device.
            $device->touch();
        } else {
            $slot = $devices->count() + 1;
            $this->checkSlot($slot);
            $label = $request->input('device_name');
            $name = is_string($label) ? mb_substr(trim(preg_replace('/[\x00-\x1f\x7f]/', '', $label)), 0, 96) : '';
            // A fresh namespace on each enrolment prevents a removed UUID being reused.
            $device = UserDevice::create([
                'user_id' => $this->user->id,
                'slot' => $slot,
                'name' => $name !== '' ? $name : null,
                'hwid_hash' => $hash,
                'uuid' => Uuid::uuid5(Str::uuid()->toString(), $hash)->toString(),
            ]);
        }
        $this->device = $device;
        return $device;
    }

    public function verify(Request $request, int $deviceId): void
    {
        $device = UserDevice::boundTo($this->user->id)->find($deviceId);
        if (!$device || !hash_equals($device->hwid_hash, $this->fingerprint($request))) {
            self::fail(403, 'DEVICE_MISMATCH', 'Thiết bị không khớp với phiên đăng nhập hoặc đã bị gỡ.');
        }
        $this->checkSlot($device->slot);
        $this->device = $device;
        $request->attributes->set('app_device', $this);
    }

    private function status(): array
    {
        if (!$this->plan) return ['NO_PLAN', 'Tài khoản chưa mua gói.'];
        if ($this->user->expired_at !== null && $this->user->expired_at <= time()) {
            return ['PLAN_EXPIRED', 'Gói của bạn đã hết hạn.'];
        }
        if ($this->user->u + $this->user->d >= $this->user->transfer_enable) {
            return ['TRAFFIC_EXHAUSTED', 'Gói của bạn đã hết dung lượng.'];
        }
        return ['ACTIVE', null];
    }

    public function details(): array
    {
        [$status, $message] = $this->status();
        $canConnect = $this->device && $status === 'ACTIVE';
        return [
            'device_id' => $this->device->id ?? null,
            'device_limit' => $this->limit(),
            'device_count' => UserDevice::boundTo($this->user->id)->count(),
            'has_plan' => (bool)$this->plan,
            'plan_status' => $status,
            'message' => $message,
            'can_connect' => $canConnect,
            'uuid' => $canConnect ? $this->device->uuid : null,
        ];
    }

    public function listing(): array
    {
        $limit = $this->limit();
        $devices = UserDevice::boundTo($this->user->id)->orderBy('slot')->get()
            ->map(fn(UserDevice $device) => [
                'id' => $device->id,
                'name' => $device->name,
                'slot' => $device->slot,
                'created_at' => $device->created_at,
                'last_login_at' => $device->updated_at,
                'within_limit' => $limit === null || $device->slot <= $limit,
            ]);
        return ['data' => $devices, 'device_limit' => $limit];
    }

    public static function vpnUser(Request $request): User
    {
        $service = $request->attributes->get('app_device');
        if (!$service || !$service->device) {
            self::fail(403, 'DEVICE_LOGIN_REQUIRED', 'Vui lòng đăng nhập trên ứng dụng bằng X-HWID.');
        }
        [$status, $message] = $service->status();
        if ($status !== 'ACTIVE') self::fail(403, $status, $message);
        // Protocol renderers read user.uuid. Never persist this per-request value.
        $user = clone $service->user;
        $user->uuid = $service->device->uuid;
        return $user;
    }

    public static function remove(int $userId, int $deviceId): void
    {
        DB::transaction(function () use ($userId, $deviceId) {
            $user = User::lockForUpdate()->findOrFail($userId);
            $device = UserDevice::boundTo($userId)->find($deviceId);
            if (!$device) self::fail(404, 'DEVICE_NOT_FOUND', 'Không tìm thấy thiết bị.');
            $slot = $device->slot;
            // Keep the numeric mapping briefly for in-flight traffic reports.
            $device->update(['slot' => null, 'name' => null, 'hwid_hash' => null, 'uuid' => null]);
            foreach (UserDevice::boundTo($userId)->where('slot', '>', $slot)->orderBy('slot')->get() as $next) {
                // Moving a slot does not count as another successful login.
                DB::table('v2_user_device')->where('id', $next->id)->update(['slot' => $slot++]);
            }
            (new AuthService($user))->removeDeviceSessions($deviceId);
        });
    }

    public static function adminRequired(): never
    {
        self::fail(403, 'DEVICE_ADMIN_REQUIRED', 'Chỉ quản trị viên được quản lý thiết bị. Vui lòng liên hệ quản trị viên nếu cần đổi máy.');
    }

    public static function fail(int $status, string $code, string $message, array $data = []): never
    {
        throw new HttpResponseException(response()->json([
            'code' => $code,
            'message' => $message,
            'data' => $data,
        ], $status));
    }
}
