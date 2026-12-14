<?php

namespace App\Http\Controllers\V1\User;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\ServerService;
use App\Services\DeviceService;
use App\Services\UserService;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class ServerController extends Controller
{
    public function fetch(Request $request)
    {
        $deviceMode = config('app.device_mode');
        $webStatus = $deviceMode && !$request->attributes->has('app_device');
        $user = $deviceMode && !$webStatus
            ? DeviceService::vpnUser($request) : User::findOrFail($request->user['id']);
        $servers = [];
        $userService = new UserService();
        if ($userService->isAvailable($user)) {
            $serverService = new ServerService();
            $servers = $serverService->getAvailableServers($user);
        }
        if ($webStatus) {
            // Only the four fields displayed by the stock node status table.
            // A web session cannot obtain a connection profile or UUID.
            $servers = array_map(static fn($node) => Arr::only($node, [
                'name', 'is_online', 'rate', 'tags',
            ]), $servers);
        }
        $eTag = sha1(json_encode($webStatus ? $servers : array_column($servers, 'cache_key')));
        if (strpos($request->header('If-None-Match'), $eTag) !== false ) {
            abort(304);
        }

        return response([
            'data' => $servers
        ])->header('ETag', "\"{$eTag}\"");
    }
}
