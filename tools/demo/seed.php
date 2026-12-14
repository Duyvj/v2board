<?php

use App\Models\Plan;
use App\Models\ServerVless;
use App\Models\User;
use App\Services\DeviceService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

if (PHP_SAPI !== 'cli' || getenv('NOI_DEMO') !== 'local-only') exit(1);
if (DB::connection()->getDriverName() !== 'sqlite' || DB::connection()->getDatabaseName() !== $state . '/demo.sqlite') {
    throw new RuntimeException('Cần cơ sở dữ liệu SQLite thử riêng.');
}
if (!Schema::hasTable('v2_user')) {
    DB::transaction(function () {
        DB::unprepared(file_get_contents(__DIR__ . '/schema.sql'));
        foreach ([['Khởi đầu', 1, 50], ['Đồng hành', 3, 150], ['Gia đình', 6, 500]] as $i => $item) {
            Plan::create(['name' => $item[0], 'device_limit' => $item[1], 'transfer_enable' => $item[2],
                'month_price' => 0, 'speed_limit' => null, 'group_id' => 1, 'show' => 1, 'sort' => $i + 1]);
        }
        foreach (['moi', 'day', 'thu'] as $account) {
            $paid = $account === 'thu';
            $user = User::create([
                'email' => $account . '@example.org', 'password' => password_hash('NoiVPN-2026', PASSWORD_DEFAULT),
                'uuid' => (string)Str::uuid(), 'token' => Str::random(32),
                'plan_id' => $paid ? 2 : null, 'group_id' => $paid ? 1 : null,
                'u' => $paid ? 1145479892 : 0, 'd' => $paid ? 2084000000 : 0,
                'transfer_enable' => $paid ? 150 * 1073741824 : 0, 'device_limit' => $paid ? 3 : null,
                'expired_at' => $paid ? time() + 30 * 86400 : 0,
            ]);
            if ($account === 'day') {
                $demo = Request::create('/', 'POST', ['device_name' => 'Điện thoại mẫu'], [], [],
                    ['HTTP_X_HWID' => Str::random(36)]);
                (new DeviceService($user))->bind($demo);
            }
        }
        ServerVless::create(['name' => 'Windows · USB', 'host' => '127.0.0.1', 'port' => 18087,
            'server_port' => 18087, 'network' => 'tcp', 'tls' => 0, 'group_id' => [1],
            'rate' => '1', 'show' => 0, 'sort' => 1]);
    });
}
