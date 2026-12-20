<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Services\DeviceService;
use Illuminate\Http\Request;

class DeviceController extends Controller
{
    public function index(Request $request)
    {
        abort_unless(config('app.device_mode'), 404);
        // The first APK requires a JSON array before it can load VPN nodes.
        // Its user agent only selects an empty compatibility response, never access.
        if ($request->attributes->has('app_device') && $request->userAgent() === 'NoiVPN/1.0.0 Android') {
            return response()->json(['data' => []]);
        }
        DeviceService::adminRequired();
    }

    public function remove()
    {
        abort_unless(config('app.device_mode'), 404);
        DeviceService::adminRequired();
    }
}
