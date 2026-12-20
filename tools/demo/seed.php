<?php

use App\Models\Plan;
use App\Models\ServerVless;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\DeviceService;
use App\Services\DeviceSharingService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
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
        DB::table('v2_knowledge')->insert([
            'language' => 'vi-VN', 'show' => 1, 'sort' => 1, 'updated_at' => time(),
            'category' => 'Bản thử Windows', 'title' => 'Đăng nhập Android và đổi máy',
            'body' => "Chọn **Tải app Android** ở **Trang Chủ**. Khi cần đổi máy, hãy liên hệ quản trị viên. Đăng xuất vẫn giữ chỗ của máy.\n\n"
                . "Trên giả lập Android Studio, nhập `http://10.0.2.2:18086` làm địa chỉ máy chủ. "
                . "Để thử qua USB, xem DOC-TRUOC.txt trong bộ cài Windows.\n\n"
                . "Bản thử chỉ dùng tài khoản mẫu và gói 0 ₫. Bạn cần node VPN riêng để kết nối Internet.",
        ]);
        foreach ([['Khởi đầu', 1, 50], ['Đồng hành', 3, 150], ['Gia đình', 6, 500]] as $i => $item) {
            Plan::create(['name' => $item[0], 'device_limit' => $item[1], 'transfer_enable' => $item[2],
                'month_price' => 0, 'speed_limit' => null, 'group_id' => 1, 'show' => 1, 'sort' => $i + 1]);
        }
        foreach (['moi', 'day', 'thu', 'quantri', 'canhbao'] as $account) {
            $paid = in_array($account, ['thu', 'canhbao'], true);
            $user = User::create([
                'email' => $account . '@example.org', 'password' => password_hash('NoiVPN-2026', PASSWORD_DEFAULT),
                'is_admin' => (int) ($account === 'quantri'),
                'uuid' => (string)Str::uuid(), 'token' => Str::random(32),
                'plan_id' => $paid ? 2 : null, 'group_id' => $paid ? 1 : null,
                'u' => $paid ? 1145479892 : 0, 'd' => $paid ? 2084000000 : 0,
                'transfer_enable' => $paid ? 150 * 1073741824 : 0, 'device_limit' => $paid ? 3 : null,
                'expired_at' => $paid ? time() + 30 * 86400 : 0,
            ]);
            if ($account === 'day' || $account === 'canhbao') {
                $name = $account === 'day' ? 'Điện thoại mẫu' : 'Pixel 8 · Máy mẫu';
                $demo = Request::create('/', 'POST', ['device_name' => $name], [], [],
                    ['HTTP_X_HWID' => Str::random(36)]);
                (new DeviceService($user))->bind($demo);
            }
        }
        ServerVless::create(['name' => 'Windows · USB', 'host' => '127.0.0.1', 'port' => 18087,
            'server_port' => 18087, 'network' => 'tcp', 'tls' => 0, 'group_id' => [1],
            'rate' => '1', 'show' => 0, 'sort' => 1]);
    });
}

// Local-only example with documentation addresses. Never rebind a removed phone.
$sample = UserDevice::where('user_id', User::where('email', 'canhbao@example.org')->value('id'))
    ->where('name', 'Pixel 8 · Máy mẫu')->whereNotNull('slot')->value('id');
if ($sample) {
    $monitor = new DeviceSharingService();
    // A restart starts a fresh two-minute example, even inside the previous TTL.
    $monitor->capture('vless:1', []);
    $monitor->scan();
    $end = now();
    try {
        foreach ([120, 60, 0] as $offset) {
            Carbon::setTestNow($end->copy()->subSeconds($offset));
            $monitor->capture('vless:1', [$sample => ['192.0.2.15', '198.51.100.31']]);
            $monitor->scan();
        }
    } finally {
        Carbon::setTestNow();
    }
}
