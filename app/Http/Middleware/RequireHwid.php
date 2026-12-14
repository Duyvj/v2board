<?php

namespace App\Http\Middleware;

use App\Services\DeviceService;
use Closure;
use Illuminate\Http\Request;

class RequireHwid
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless(config('app.device_mode'), 404);
        DeviceService::hwid($request);
        return $next($request);
    }
}
