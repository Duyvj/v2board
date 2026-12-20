<?php

namespace App\Http\Controllers\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\DeviceService;
use App\Services\DeviceSharingService;
use Illuminate\Http\Request;

// All routes are in AdminRoute's authenticated admin group.
class DeviceController extends Controller
{
    public function index(Request $request)
    {
        abort_unless(config('app.device_mode'), 404);
        $input = $request->validate(['email' => 'required|string|email|max:64']);
        $user = User::where('email', $input['email'])->first();
        if (!$user || strcasecmp($user->email, $input['email']) !== 0) {
            DeviceService::fail(404, 'ACCOUNT_NOT_FOUND', 'Không tìm thấy tài khoản với email này.');
        }
        $result = (new DeviceService($user))->listing();
        return response()->json($result + ['account' => $user->only(['id', 'email'])])
            ->header('Cache-Control', 'private, no-store');
    }

    public function alerts(Request $request, DeviceSharingService $service)
    {
        abort_unless(config('app.device_mode'), 404);
        $input = $request->validate(['page' => 'sometimes|integer|min:1']);
        $enabled = (bool)config('app.device_sharing_alerts');
        $result = $enabled ? $service->overview((int)($input['page'] ?? 1)) : ['data' => []];
        return response()->json(['enabled' => $enabled] + $result)
            ->header('Cache-Control', 'private, no-store');
    }

    public function remove(Request $request)
    {
        abort_unless(config('app.device_mode'), 404);
        $input = $request->validate([
            'user_id' => 'required|integer|min:1',
            'device_id' => 'required|integer|min:1',
        ]);
        DeviceService::remove((int)$input['user_id'], (int)$input['device_id']);
        return response()->json(['data' => true]);
    }
}
