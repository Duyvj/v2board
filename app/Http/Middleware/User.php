<?php

namespace App\Http\Middleware;

use App\Services\AuthService;
use App\Services\DeviceService;
use Closure;

class User
{
    /**
     * Handle an incoming request.
     *
     * @param \Illuminate\Http\Request $request
     * @param \Closure $next
     * @return mixed
     */
    public function handle($request, Closure $next)
    {
        $user = AuthService::authenticate($request);
        if (!$user && config('app.device_mode')) {
            DeviceService::fail(401, 'LOGIN_REQUIRED', 'Phiên đăng nhập đã hết hạn. Vui lòng đăng nhập lại.');
        }
        if (!$user) abort(403, '未登录或登陆已过期');
        $request->merge([
            'user' => $user
        ]);
        return $next($request)->header('Cache-Control', 'private, no-store');
    }
}
