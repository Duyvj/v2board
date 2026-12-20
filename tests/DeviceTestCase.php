<?php

namespace Tests;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

abstract class DeviceTestCase extends TestCase
{
    protected const PASSWORD = 'password-for-tests';
    protected const LOGIN = '/api/v1/app/login';
    protected const SUB = '/api/v1/client/subscribe';
    protected const NODE = '/api/v1/server/UniProxy/user?node_type=vless&node_id=1&token=test-node';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => str_repeat('k', 32),
            'app.device_mode' => true,
            'app.device_sharing_alerts' => true,
            'cache.default' => 'array',
            'logging.default' => 'single',
            'database.default' => 'sqlite',
            'database.connections.sqlite.url' => null,
            'database.connections.sqlite.database' => ':memory:',
            'queue.default' => 'sync',
            'v2board' => [
                'server_token' => 'test-node', 'subscribe_url' => 'https://vpn.example',
                'secure_path' => config('v2board.secure_path',
                    config('v2board.frontend_admin_path', hash('crc32b', config('app.key')))),
            ],
        ]);
        DB::purge('sqlite');
        DB::unprepared(file_get_contents(base_path('tools/demo/schema.sql')));
        DB::table('v2_plan')->insert([
            'id' => 1, 'name' => 'Pro', 'device_limit' => 2, 'month_price' => 0, 'transfer_enable' => 100,
        ]);
        DB::table('v2_server_vless')->insert([
            'id' => 1, 'name' => 'Test', 'host' => 'example.org', 'port' => 443, 'group_id' => '[1]',
            'show' => 1, 'rate' => '1', 'network' => 'tcp', 'tls' => 0, 'sort' => 1, 'updated_at' => time(),
        ]);
    }

    protected function account(array $changes = []): User
    {
        return User::create($changes + [
            'email' => 'member@example.org', 'password' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'uuid' => (string)Str::uuid(), 'token' => Str::random(32), 'group_id' => 1,
            'plan_id' => 1, 'device_limit' => 2, 'speed_limit' => 50, 'expired_at' => null,
            'transfer_enable' => 100000, 'u' => 0, 'd' => 0,
        ]);
    }

    protected function login(User $user, ?string $hwid, string $url = self::LOGIN, string $password = self::PASSWORD)
    {
        return $this->postJson($url, ['email' => $user->email, 'password' => $password],
            $hwid === null ? [] : ['X-HWID' => $hwid]);
    }

    protected function headers(array $data, string $hwid): array
    {
        return ['Authorization' => 'Bearer ' . $data['auth_data'], 'X-HWID' => $hwid];
    }

    protected function adminUrl(string $path): string
    {
        return '/api/v1/' . config('v2board.secure_path') . '/' . $path;
    }

    protected function webHeaders(User $user): array
    {
        $token = $this->login($user, null, '/api/v1/passport/auth/login')->assertOk()->json('data.auth_data');
        return ['Authorization' => $token];
    }

    protected function adminHeaders(User $user): array
    {
        $response = $this->login($user, null, $this->adminUrl('auth/login'))->assertOk()->assertJsonPath('data.is_admin', 1);
        return ['Authorization' => $response->json('data.auth_data')];
    }

    protected function purchaseCode(array $headers, string $path = 'user/getQuickLoginUrl'): string
    {
        $url = $this->postJson('/api/v1/' . $path, ['redirect' => 'plans'], $headers)->assertOk()->json('data');
        parse_str(explode('?', parse_url($url, PHP_URL_FRAGMENT), 2)[1], $fields);
        $this->assertSame('plans', $fields['redirect']);
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{32}\z/', $fields['verify']);
        return $fields['verify'];
    }
}
