<?php

namespace App\Http\Controllers\V1\Passport;

use App\Http\Controllers\Controller;
use App\Http\Requests\Passport\AuthForget;
use App\Http\Requests\Passport\AuthLogin;
use App\Http\Requests\Passport\AuthRegister;
use App\Jobs\SendEmailJob;
use App\Models\InviteCode;
use App\Models\Plan;
use App\Models\User;
use App\Services\AccountDeletionService;
use App\Services\AuthService;
use App\Services\DeviceService;
use App\Utils\CacheKey;
use App\Utils\Dict;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use ReCaptcha\ReCaptcha;

class AuthController extends Controller
{
    private function loginResponse(Request $request, User $user)
    {
        $data = (new AuthService($user))->generateAuthData($request);
        $response = ['data' => $data];
        if (isset($data['message'])) {
            $response['code'] = $data['plan_status'];
            $response['message'] = $data['message'];
        }
        return response()->json($response)->header('Cache-Control', 'private, no-store');
    }

    public function register(AuthRegister $request)
    {
        if (config('app.device_mode') && $request->hasHeader('X-HWID')) {
            DeviceService::hwid($request);
        }
        if ((int)config('v2board.register_limit_by_ip_enable', 0)) {
            $registerCountByIP = Cache::get(CacheKey::get('REGISTER_IP_RATE_LIMIT', $request->ip())) ?? 0;
            if ((int)$registerCountByIP >= (int)config('v2board.register_limit_count', 3)) {
                abort(500, __('Register frequently, please try again after :minute minute', [
                    'minute' => config('v2board.register_limit_expire', 60)
                ]));
            }
        }
        if ((int)config('v2board.recaptcha_enable', 0)) {
            $recaptcha = new ReCaptcha(config('v2board.recaptcha_key'));
            $recaptchaResp = $recaptcha->verify($request->input('recaptcha_data'));
            if (!$recaptchaResp->isSuccess()) {
                abort(500, __('Invalid code is incorrect'));
            }
        }
        if ((int)config('v2board.email_whitelist_enable', 0)) {
            if (!Helper::emailSuffixVerify(
                $request->input('email'),
                config('v2board.email_whitelist_suffix', Dict::EMAIL_WHITELIST_SUFFIX_DEFAULT))
            ) {
                abort(500, __('Email suffix is not in the Whitelist'));
            }
        }
        if ((int)config('v2board.email_gmail_limit_enable', 0)) {
            $prefix = explode('@', $request->input('email'))[0];
            if (strpos($prefix, '.') !== false || strpos($prefix, '+') !== false) {
                abort(500, __('Gmail alias is not supported'));
            }
        }
        if ((int)config('v2board.stop_register', 0)) {
            abort(500, __('Registration has closed'));
        }
        if ((int)config('v2board.invite_force', 0)) {
            if (empty($request->input('invite_code'))) {
                abort(500, __('You must use the invitation code to register'));
            }
        }
        $email = $request->input('email');
        $cacheKeyEmail = is_string($email) ? strtolower(trim($email)) : '';
        if ((int)config('v2board.email_verify', 0)) {
            $inputCode = $request->input('email_code');
            if (!is_string($inputCode) || !preg_match('/^\d{6}$/', $inputCode)) {
                abort(500, __('Incorrect email verification code'));
            }
            $cachedCode = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $cacheKeyEmail));
            if ($cachedCode === null || $cachedCode === '' || !hash_equals((string)$cachedCode, $inputCode)) {
                abort(500, __('Incorrect email verification code'));
            }
        }
        $password = $request->input('password');
        $exist = User::where('email', $email)->first();
        if ($exist) {
            abort(500, __('Email already exists'));
        }
        $user = new User();
        $user->email = $email;
        $user->password = password_hash($password, PASSWORD_DEFAULT);
        $user->uuid = Helper::guid(true);
        $user->token = Helper::guid();
        if ($request->input('invite_code')) {
            $inviteCode = InviteCode::where('code', $request->input('invite_code'))
                ->where('status', 0)
                ->first();
            if (!$inviteCode) {
                if ((int)config('v2board.invite_force', 0)) {
                    abort(500, __('Invalid invitation code'));
                }
            } else {
                $user->invite_user_id = $inviteCode->user_id ? $inviteCode->user_id : null;
                if (!(int)config('v2board.invite_never_expire', 0)) {
                    $inviteCode->status = 1;
                    $inviteCode->save();
                }
            }
        }

        // try out
        if ((int)config('v2board.try_out_plan_id', 0) && !AccountDeletionService::trialUsed($email)) {
            $plan = Plan::find(config('v2board.try_out_plan_id'));
            if ($plan) {
                $user->transfer_enable = $plan->transfer_enable * 1073741824;
                $user->device_limit = $plan->device_limit;
                $user->plan_id = $plan->id;
                $user->group_id = $plan->group_id;
                $user->expired_at = time() + (config('v2board.try_out_hour', 1) * 3600);
                $user->speed_limit = $plan->speed_limit;
            }
        }

        if (!$user->save()) {
            abort(500, __('Register failed'));
        }
        if ((int)config('v2board.email_verify', 0)) {
            Cache::forget(CacheKey::get('EMAIL_VERIFY_CODE', $cacheKeyEmail));
        }

        if ((int)config('v2board.register_limit_by_ip_enable', 0)) {
            Cache::put(
                CacheKey::get('REGISTER_IP_RATE_LIMIT', $request->ip()),
                (int)$registerCountByIP + 1,
                (int)config('v2board.register_limit_expire', 60) * 60
            );
        }

        return $this->loginResponse($request, $user);
    }

    public function login(AuthLogin $request)
    {
        return $this->loginResponse($request, $this->verifiedUser($request->input('email'), $request->input('password')));
    }

    /** Public web form. It also works for people who have already removed the app. */
    public function deleteAccount(AuthLogin $request)
    {
        return $this->erase($request->input('email'), $request->input('password'));
    }

    /** Signed-in customers still confirm the password, so a stolen session is not enough. */
    public function deleteOwnAccount(Request $request)
    {
        $request->validate(['password' => 'required|string|max:255'], [
            'password.*' => __('Password can not be empty'),
        ]);
        return $this->erase($request->user['email'], $request->input('password'));
    }

    private function erase(string $email, string $password)
    {
        (new AccountDeletionService())->erase($this->verifiedUser($email, $password));
        return response()->json(['data' => true])->header('Cache-Control', 'private, no-store');
    }

    private function verifiedUser(string $email, string $password): User
    {
        if ((int)config('v2board.password_limit_enable', 1)) {
            $passwordErrorCount = (int)Cache::get(CacheKey::get('PASSWORD_ERROR_LIMIT', $email), 0);
            if ($passwordErrorCount >= (int)config('v2board.password_limit_count', 5)) {
                abort(500, __('There are too many password errors, please try again after :minute minutes.', [
                    'minute' => config('v2board.password_limit_expire', 60)
                ]));
            }
        }

        $user = User::where('email', $email)->first();
        if (!$user) {
            abort(500, __('Incorrect email or password'));
        }
        if (!Helper::multiPasswordVerify(
            $user->password_algo,
            $user->password_salt,
            $password,
            $user->password)
        ) {
            if ((int)config('v2board.password_limit_enable', 1)) {
                Cache::put(
                    CacheKey::get('PASSWORD_ERROR_LIMIT', $email),
                    (int)$passwordErrorCount + 1,
                    60 * (int)config('v2board.password_limit_expire', 60)
                );
            }
            abort(500, __('Incorrect email or password'));
        }

        if ($user->banned) {
            abort(500, __('Your account has been suspended'));
        }

        return $user;
    }

    public function token2Login(Request $request)
    {
        $request->validate([
            'token' => 'nullable|string',
            'verify' => ['required_without:token', 'string', 'regex:/\A[a-f0-9]{32}\z/'],
            'redirect' => 'nullable|string|max:255',
        ]);
        if ($request->input('token')) {
            return redirect()->to($this->quickLoginUrl($request->input('token'), $request->input('redirect')));
        }

        // Purchase links can only open the customer site. Enrolment requires a password.
        if (config('app.device_mode') && $request->hasHeader('X-HWID')) {
            DeviceService::fail(403, 'WEB_LOGIN_ONLY', 'Liên kết này chỉ dùng để đăng nhập trang khách hàng.');
        }
        $key = CacheKey::get('TEMP_TOKEN', $request->input('verify'));
        $ticket = Cache::lock('redeem:' . hash('sha256', $key), 10)->get(fn() => Cache::pull($key));
        if (!is_array($ticket) || !isset($ticket['user_id'], $ticket['session_id'])) abort(500, __('Token error'));
        $user = User::find($ticket['user_id']);
        if (!$user || $user->banned) abort(500, __('Token error'));
        $request->attributes->set('quick_login_session', $ticket['session_id']);
        return $this->loginResponse($request, $user);
    }

    public function getQuickLoginUrl(Request $request)
    {
        $request->validate(['redirect' => 'nullable|string|max:255']);
        $code = Helper::guid();
        Cache::put(CacheKey::get('TEMP_TOKEN', $code), [
            'user_id' => $request->user['id'],
            'session_id' => $request->attributes->get('session_id'),
        ], 60);
        return response()->json(['data' => $this->quickLoginUrl($code, $request->input('redirect'))])
            ->header('Cache-Control', 'private, no-store');
    }

    private function quickLoginUrl(string $code, ?string $destination): string
    {
        $origin = rtrim(config('v2board.app_url') ?: url('/'), '/');
        return $origin . '/#/login?' . http_build_query(['verify' => $code, 'redirect' => $destination ?: 'dashboard']);
    }

    public function forget(AuthForget $request)
    {
        $email     = $request->input('email');
        $inputCode = $request->input('email_code');
        $password  = $request->input('password');

        if (!is_string($email) || !is_string($inputCode) || !is_string($password)) {
            abort(500, __('Incorrect email verification code'));
        }
        if (!preg_match('/^\d{6}$/', $inputCode)) {
            abort(500, __('Incorrect email verification code'));
        }

        $cacheKeyEmail         = strtolower(trim($email));
        $forgetRequestLimitKey = CacheKey::get('FORGET_REQUEST_LIMIT', $cacheKeyEmail);
        $forgetRequestLimit    = (int)Cache::get($forgetRequestLimitKey);
        if ($forgetRequestLimit >= 3) {
            abort(500, __('Reset failed, Please try again later'));
        }

        $cachedCode = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $cacheKeyEmail));
        if ($cachedCode === null || $cachedCode === '' || !hash_equals((string)$cachedCode, $inputCode)) {
            Cache::put($forgetRequestLimitKey, $forgetRequestLimit + 1, 300);
            abort(500, __('Incorrect email verification code'));
        }
        $user = User::where('email', $email)->first();
        if (!$user) {
            abort(500, __('This email is not registered in the system'));
        }
        // 数据库排序规则会把 á/a 等视为相等，必须按字节确认是同一个邮箱
        if (strtolower($user->email) !== $cacheKeyEmail) {
            abort(500, __('Incorrect email verification code'));
        }
        $user->password      = password_hash($password, PASSWORD_DEFAULT);
        $user->password_algo = null;
        $user->password_salt = null;
        if (!$user->save()) {
            abort(500, __('Reset failed'));
        }
        Cache::forget(CacheKey::get('EMAIL_VERIFY_CODE', $cacheKeyEmail));
        (new AuthService($user))->removeAllSession();
        return response([
            'data' => true
        ]);
    }
}
