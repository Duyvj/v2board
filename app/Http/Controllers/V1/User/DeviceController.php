<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\DeviceService;
use Illuminate\Http\Request;

class DeviceController extends Controller
{
    public function index(Request $request)
    {
        abort_unless(config('app.device_mode'), 404);
        $userId = $request->user['id'];
        $service = $request->attributes->get('app_device')
            ?? new DeviceService(User::findOrFail($userId));
        return response()->json($service->listing());
    }

    public function remove(Request $request)
    {
        abort_unless(config('app.device_mode'), 404);
        $request->validate(['device_id' => 'required|integer|min:1']);
        DeviceService::remove($request->user['id'], (int)$request->input('device_id'));
        return response()->json(['data' => true]);
    }
}
