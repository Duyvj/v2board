<?php

namespace App\Http\Middleware;

use App\Services\AuthService;
use Closure;

class Admin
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
        if (!$user || !$user['is_admin']) abort(403, '未登录或登陆已过期');
        $request->attributes->set('v2board_admin', true);
        $request->merge([
            'user' => $user
        ]);
        return $next($request);
    }
}
