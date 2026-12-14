<?php

namespace Tests\Feature;

use App\Jobs\StatServerJob;
use App\Jobs\StatUserJob;
use App\Jobs\TrafficFetchJob;
use App\Models\User;
use App\Models\UserDevice;
use App\Services\AuthService;
use App\Services\ServerService;
use App\Services\UserService;
use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class DeviceAccessTest extends TestCase
{
    private const PASSWORD = 'password-for-tests';
    private const LOGIN = '/api/v1/app/login';
    private const SUB = '/api/v1/client/subscribe';
    private const NODE = '/api/v1/server/UniProxy/user?node_type=vless&node_id=1&token=test-node';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => str_repeat('k', 32),
            'app.device_mode' => true,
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

    private function account(array $changes = []): User
    {
        return User::create($changes + [
            'email' => 'member@example.org', 'password' => password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]),
            'uuid' => (string)Str::uuid(), 'token' => Str::random(32), 'group_id' => 1,
            'plan_id' => 1, 'device_limit' => 2, 'speed_limit' => 50, 'expired_at' => null,
            'transfer_enable' => 100000, 'u' => 0, 'd' => 0,
        ]);
    }

    private function login(User $user, ?string $hwid, string $url = self::LOGIN, string $password = self::PASSWORD)
    {
        return $this->postJson($url, ['email' => $user->email, 'password' => $password],
            $hwid === null ? [] : ['X-HWID' => $hwid]);
    }

    private function headers(array $data, string $hwid): array
    {
        return ['Authorization' => 'Bearer ' . $data['auth_data'], 'X-HWID' => $hwid];
    }

    public function test_no_plan_allows_one_device_without_vpn_then_purchase_activates_it(): void
    {
        $user = $this->account(['plan_id' => null, 'device_limit' => 99]);
        $login = $this->login($user, 'first')->assertOk()->assertJson([
            'code' => 'NO_PLAN', 'message' => 'Tài khoản chưa mua gói.',
            'data' => ['device_limit' => 1, 'device_count' => 1, 'has_plan' => false, 'can_connect' => false, 'uuid' => null],
        ])->json('data');
        $headers = $this->headers($login, 'first');
        $this->getJson('/api/v1/user/checkLogin', $headers)->assertOk()->assertJsonPath('data.is_login', true);
        $this->getJson(self::SUB, $headers)->assertForbidden()->assertJsonPath('code', 'NO_PLAN');
        $this->getJson(self::NODE)->assertJsonPath('users', []);
        $this->login($user, 'second')->assertForbidden()->assertJsonPath('code', 'DEVICE_LIMIT_EXCEEDED');
        $this->assertCount(1, (new AuthService($user))->getSessions());
        $this->login($user, 'first')->assertOk()->assertJsonPath('data.device_id', $login['device_id']);
        $user->update(['plan_id' => 1, 'device_limit' => 2]);
        $this->getJson('/api/v1/user/getSubscribe', $headers)->assertOk()->assertJsonPath('data.can_connect', true);
        $this->login($user, 'second')->assertOk()->assertJsonPath('data.device_count', 2);
    }

    public function test_hwid_and_credentials_are_checked_before_registering_a_device(): void
    {
        $user = $this->account();
        foreach ([null, '', 'two values', 'a,b', str_repeat('x', 256)] as $hwid) {
            $this->login($user, $hwid)->assertStatus(422)->assertJsonPath('code', 'INVALID_HWID');
        }
        $this->login($user, 'A', self::LOGIN, 'wrong-password')->assertStatus(500);
        $user->update(['banned' => 1]);
        $this->login($user, 'A')->assertStatus(500);
        $this->assertSame(0, UserDevice::count());
        $this->assertEmpty((new AuthService($user))->getSessions());
    }

    public function test_registration_and_quick_login_obey_the_same_limit(): void
    {
        $fields = ['email' => 'new@example.org', 'password' => self::PASSWORD];
        $this->postJson('/api/v1/app/register', $fields)->assertStatus(422);
        $this->assertSame(0, User::count());
        $this->postJson('/api/v1/app/register', $fields, ['X-HWID' => 'ios-A'])
            ->assertOk()->assertJsonPath('data.plan_status', 'NO_PLAN');
        $user = User::firstOrFail();
        Cache::put(CacheKey::get('TEMP_TOKEN', 'sample'), $user->id, 60);
        $this->getJson('/api/v1/passport/auth/token2Login?verify=sample', ['X-HWID' => 'ios-B'])
            ->assertForbidden()->assertJsonPath('code', 'DEVICE_LIMIT_EXCEEDED');
        $this->assertSame(1, UserDevice::count());
    }

    public function test_one_stable_uuid_per_account_and_device_in_auth_profile_subscription_and_node_list(): void
    {
        $user = $this->account(['device_limit' => null]);
        $a = $this->login($user, 'device-A')->assertOk()->json('data');
        $b = $this->login($user, 'device-B', '/api/v1/passport/auth/login')->assertOk()->json('data');
        $this->assertNotSame($user->uuid, $a['uuid']);
        $this->assertNotSame($a['uuid'], $b['uuid']);
        $this->assertTrue(Str::isUuid($a['uuid']));
        $this->assertNotSame('device-A', UserDevice::find($a['device_id'])->hwid_hash);
        $this->login($user, 'device-C')->assertForbidden()->assertJson([
            'code' => 'DEVICE_LIMIT_EXCEEDED', 'data' => ['device_count' => 2, 'device_limit' => 2],
        ])->assertDontSee('auth_data');
        $this->login($user, 'device-A')->assertOk()->assertJsonPath('data.uuid', $a['uuid']);
        $headers = $this->headers($a, 'device-A');
        $this->getJson('/api/v1/user/info', $headers)->assertOk()->assertJsonPath('data.uuid', $a['uuid']);
        $this->getJson('/api/v1/user/getSubscribe', $headers)->assertOk()->assertJsonPath('data.uuid', $a['uuid'])
            ->assertJsonPath('data.subscribe_url', 'https://vpn.example/api/v1/client/subscribe')->assertDontSee('"token"', false);
        $config = $this->getJson(self::SUB . '?flag=sing-box%201.12.25', $headers)->assertOk();
        $this->assertStringContainsString($a['uuid'], $config->getContent());
        $this->assertStringNotContainsString($b['uuid'], $config->getContent());
        $this->assertStringNotContainsString($user->uuid, $config->getContent());
        $this->getJson('/api/v1/app/nodes', $headers)->assertOk()
            ->assertJsonPath('data.0.outbound.uuid', $a['uuid'])
            ->assertJsonPath('data.0.outbound.type', 'vless')->assertDontSee($user->uuid);
        $node = $this->getJson(self::NODE)->assertOk();
        $this->assertSame([$a['uuid'], $b['uuid']], array_column($node->json('users'), 'uuid'));
        $this->assertSame([$a['device_id'], $b['device_id']], array_column($node->json('users'), 'id'));
        $this->assertSame(50, $node->json('users.0.speed_limit'));
        $this->assertArrayNotHasKey('device_limit', $node->json('users.0'));
        $other = $this->account(['email' => 'second@example.org']);
        $this->assertNotSame($a['uuid'], $this->login($other, 'device-A')->assertOk()->json('data.uuid'));
    }

    public function test_web_and_legacy_tokens_cannot_issue_vpn_credentials_or_spoof_a_device(): void
    {
        $user = $this->account();
        $web = $this->login($user, null, '/api/v1/passport/auth/login')->assertOk()->json('data');
        $this->assertSame(0, UserDevice::count());
        $app = $this->login($user, 'device-A')->assertOk()->json('data');
        $this->getJson('/api/v1/user/info', $this->headers($web, 'device-A'))->assertJsonPath('data.uuid', null);
        $this->getJson(self::SUB . '?token=' . $user->token, ['X-HWID' => 'device-A'])->assertUnauthorized();
        $this->getJson(self::SUB, $this->headers($web, 'device-A'))->assertForbidden();
        $this->getJson(self::SUB, $this->headers($app, 'device-B'))->assertForbidden()->assertJsonPath('code', 'DEVICE_MISMATCH');
        $this->getJson('/api/v1/user/info', ['Authorization' => $app['auth_data']])->assertStatus(422);
        $this->getJson('/api/v1/user/getActiveSession', $this->headers($app, 'device-A'))->assertDontSee($web['auth_data']);
        $this->getJson(self::SUB, $this->headers($app, 'device-A'))->assertOk();
        $user->update(['banned' => 1]);
        $this->getJson(self::SUB, $this->headers($app, 'device-A'))->assertUnauthorized();
        $this->getJson(self::NODE)->assertJsonPath('users', []);
    }

    public function test_downgrade_revocation_reenrolment_and_late_traffic(): void
    {
        $user = $this->account();
        $a = $this->login($user, 'device-A')->json('data');
        $b = $this->login($user, 'device-B')->json('data');
        $headers = $this->headers($a, 'device-A');
        $user->update(['device_limit' => 1]);
        $this->login($user, 'device-B')->assertForbidden();
        $this->getJson(self::SUB, $this->headers($b, 'device-B'))->assertForbidden();
        $this->getJson(self::NODE)->assertJsonCount(1, 'users')->assertJsonPath('users.0.uuid', $a['uuid']);
        $this->getJson('/api/v1/user/devices', $headers)->assertJsonPath('data.1.within_limit', false)
            ->assertJsonPath('data.0.is_current', true)->assertDontSee('hwid_hash')->assertDontSee($a['uuid']);
        $other = $this->account(['email' => 'other@example.org']);
        $c = $this->login($other, 'device-C')->json('data');
        $this->postJson('/api/v1/user/devices/remove', ['device_id' => $c['device_id']], $headers)->assertNotFound();
        $this->postJson('/api/v1/user/devices/remove', ['device_id' => $a['device_id']], $headers)->assertOk();
        $this->getJson(self::SUB, $headers)->assertUnauthorized();
        $this->getJson(self::NODE)->assertJsonPath('users.0.uuid', $b['uuid'])->assertDontSee($a['uuid']);
        $user->update(['device_limit' => 2]);
        $new = $this->login($user, 'device-A')->assertOk()->json('data');
        $this->assertNotSame($new['uuid'], $a['uuid']);
        $reports = [$a['device_id'] => [10, 5], $b['device_id'] => [5, 25], $c['device_id'] => [1, 2], 555 => [99, 99]];
        $service = new UserService();
        $this->assertSame([$user->id => [15, 30], $other->id => [1, 2]], $service->groupDeviceReports($reports, true));
        Queue::fake();
        $service->trafficFetch(['id' => 1, 'rate' => '1'], 'vless', $reports);
        foreach ([StatServerJob::class, StatUserJob::class, TrafficFetchJob::class] as $job) {
            Queue::assertPushed($job, 1);
        }
    }

    public function test_expiry_quota_reset_and_unlimited_plan(): void
    {
        $user = $this->account(['device_limit' => 0]);
        $a = $this->login($user, 'A')->assertJsonPath('data.device_limit', null)->json('data');
        foreach (['B', 'C', 'D'] as $id) $this->login($user, $id)->assertOk();
        $headers = $this->headers($a, 'A');
        $user->update(['expired_at' => time() - 10]);
        $this->getJson(self::SUB, $headers)->assertForbidden()->assertJsonPath('code', 'PLAN_EXPIRED');
        $user->update(['expired_at' => null, 'd' => $user->transfer_enable]);
        $this->getJson(self::SUB, $headers)->assertForbidden()->assertJsonPath('code', 'TRAFFIC_EXHAUSTED');
        $this->assertCount(0, (new ServerService())->getAvailableUsers([1]));
        $user->update(['d' => 0]);
        $this->getJson('/api/v1/user/resetSecurity', $headers)->assertOk();
        $this->assertCount(0, (new ServerService())->getAvailableUsers([1]));
        $this->getJson(self::SUB, $headers)->assertUnauthorized();
        $this->assertNotSame($a['uuid'], $this->login($user, 'A')->assertOk()->json('data.uuid'));
    }

    public function test_web_checkout_activates_the_existing_app_session_without_enrolling_again(): void
    {
        $user = $this->account(['plan_id' => null, 'group_id' => null, 'expired_at' => 0, 'transfer_enable' => 0]);
        $app = $this->login($user, 'phone')->assertJsonPath('code', 'NO_PLAN')->json('data');
        $web = $this->login($user, null, '/api/v1/passport/auth/login')->assertOk()->json('data');
        $this->assertArrayNotHasKey('token', $web);
        $auth = ['Authorization' => 'Bearer ' . $web['auth_data']];
        $trade = $this->postJson('/api/v1/user/order/save', [
            'plan_id' => 1, 'period' => 'month_price',
        ], $auth)->assertOk()->json('data');
        $this->postJson('/api/v1/user/order/checkout', ['trade_no' => $trade], $auth)
            ->assertOk()->assertJsonPath('type', -1);
        $this->getJson('/api/v1/user/order/check?trade_no=' . $trade, $auth)->assertJsonPath('data', 3);
        $profile = $this->getJson('/api/v1/user/getSubscribe', $this->headers($app, 'phone'))
            ->assertOk()->assertJsonPath('data.plan_status', 'ACTIVE')->assertJsonPath('data.device_count', 1)
            ->assertJsonPath('data.device_id', $app['device_id'])->assertJsonPath('data.device_limit', 2);
        $this->assertTrue(Str::isUuid($profile->json('data.uuid')));
        $this->assertSame($profile->json('data.uuid'), $this->getJson(self::NODE)->json('users.0.uuid'));
    }

    public function test_logout_keeps_device_and_one_time_web_login_has_no_vpn_rights(): void
    {
        $user = $this->account(['device_limit' => 1]);
        $device = $this->postJson(self::LOGIN, [
            'email' => $user->email, 'password' => self::PASSWORD, 'device_name' => 'Điện thoại của Ngọc',
        ], ['X-HWID' => 'A'])->assertOk()->json('data');
        $headers = $this->headers($device, 'A');
        $url = $this->postJson('/api/v1/user/getQuickLoginUrl', ['redirect' => 'plans'], $headers)
            ->assertOk()->json('data');
        parse_str(explode('?', parse_url($url, PHP_URL_FRAGMENT))[1], $fields);
        $this->assertSame('plans', $fields['redirect']);
        $link = '/api/v1/passport/auth/token2Login';
        $web = $this->postJson($link, ['verify' => $fields['verify']])->assertOk()->json('data');
        $this->postJson($link, ['verify' => $fields['verify']])->assertStatus(500);
        $webAuth = ['Authorization' => $web['auth_data']];
        $this->getJson('/api/v1/user/devices', $webAuth)->assertJsonPath('data.0.name', 'Điện thoại của Ngọc')
            ->assertJsonPath('data.0.is_current', false);
        $this->getJson(self::SUB, $webAuth)->assertForbidden();
        $this->postJson('/api/v1/user/logout', [], $headers)->assertOk();
        $this->getJson(self::SUB, $headers)->assertUnauthorized();
        $this->getJson('/api/v1/user/info', $webAuth)->assertOk();
        $this->login($user, 'B')->assertForbidden();
        $this->login($user, 'A')->assertOk()->assertJsonPath('data.uuid', $device['uuid']);
        $this->assertSame(1, UserDevice::count());
    }

    public function test_admin_can_find_devices_and_revoke_one_without_exposing_uuids(): void
    {
        $user = $this->account();
        $first = $this->login($user, 'A')->json('data');
        $other = $this->login($user, 'B')->json('data');
        $admin = $this->account(['email' => 'admin@example.org', 'is_admin' => 1]);
        $web = $this->login($admin, null, '/api/v1/passport/auth/login')->json('data');
        $auth = ['Authorization' => $web['auth_data']];
        $prefix = $this->getJson('/api/v1/user/info', $auth)->assertOk()->json('data.admin_path');
        $this->assertNotEmpty($prefix);
        $endpoint = '/api/v1/' . $prefix . '/user/devices';
        $params = ['email' => $user->email];
        $this->getJson('/api/v1/user/info', $this->headers($first, 'A'))->assertDontSee('admin_path');
        $this->postJson($endpoint, $params, $this->headers($first, 'A'))->assertForbidden();
        $this->postJson($endpoint, $params, $auth)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('account.id', $user->id)->assertDontSee('hwid_hash')->assertDontSee($first['uuid']);
        $this->postJson($endpoint . '/remove', [
            'user_id' => $admin->id, 'device_id' => $first['device_id'],
        ], $auth)->assertNotFound();
        $this->postJson($endpoint . '/remove', [
            'user_id' => $user->id, 'device_id' => $first['device_id'],
        ], $auth)->assertOk();
        $this->getJson(self::SUB, $this->headers($first, 'A'))->assertUnauthorized();
        $this->getJson(self::SUB, $this->headers($other, 'B'))->assertOk();
        $this->getJson(self::NODE)->assertJsonCount(1, 'users')->assertJsonPath('users.0.uuid', $other['uuid']);
    }

    public function test_admin_can_apply_a_plan_limit_without_losing_optional_fields_or_oldest_device(): void
    {
        DB::table('v2_plan')->where('id', 1)->update(['speed_limit' => 50]);
        $user = $this->account();
        $a = $this->login($user, 'A')->json('data');
        $b = $this->login($user, 'B')->json('data');
        $admin = $this->account(['email' => 'admin@example.org', 'is_admin' => 1, 'plan_id' => null]);
        $web = $this->login($admin, null, '/api/v1/passport/auth/login')->json('data');
        $auth = ['Authorization' => $web['auth_data']];
        $prefix = $this->getJson('/api/v1/user/info', $auth)->json('data.admin_path');
        $url = "/api/v1/{$prefix}/plan/save";
        $plan = ['id' => 1, 'name' => 'Pro', 'transfer_enable' => 100, 'group_id' => 1, 'force_update' => 1];
        $this->postJson($url, $plan + ['device_limit' => -1], $auth)->assertUnprocessable();
        $this->postJson($url, $plan + ['device_limit' => 1], $auth)->assertOk();
        $this->postJson($url, $plan, $auth)->assertOk();
        $this->assertSame(1, $user->fresh()->device_limit);
        $this->assertSame(50, $user->fresh()->speed_limit);
        $this->getJson(self::SUB, $this->headers($a, 'A'))->assertOk();
        $this->getJson(self::SUB, $this->headers($b, 'B'))->assertForbidden()
            ->assertJsonPath('code', 'DEVICE_LIMIT_EXCEEDED');
        $this->getJson(self::NODE)->assertJsonCount(1, 'users')->assertJsonPath('users.0.uuid', $a['uuid']);
        $this->postJson($url, $plan + ['device_limit' => null], $auth)->assertOk();
        $this->assertNull($user->fresh()->device_limit);
        $this->getJson(self::SUB, $this->headers($b, 'B'))->assertOk();
    }

    public function test_admin_edit_keeps_group_and_resets_sessions_when_changing_password(): void
    {
        $admin = $this->account(['email' => 'admin@example.org', 'is_admin' => 1]);
        $web = $this->login($admin, null, '/api/v1/passport/auth/login')->json('data');
        $auth = ['Authorization' => $web['auth_data']];
        $prefix = $this->getJson('/api/v1/user/info', $auth)->json('data.admin_path');
        $url = "/api/v1/{$prefix}/user/update";
        $user = $this->account(['invite_user_id' => $admin->id]);
        $a = $this->login($user, 'A')->json('data');
        $data = ['id' => $user->id, 'email' => $user->email, 'banned' => 0, 'is_admin' => 0, 'is_staff' => 0];
        $this->postJson($url, $data + ['device_limit' => -1], $auth)->assertUnprocessable();
        $this->postJson($url, $data + ['device_limit' => 1], $auth)->assertOk();
        $this->assertSame($admin->id, $user->fresh()->invite_user_id);
        $this->assertSame(1, $user->fresh()->group_id);
        $this->getJson(self::NODE)->assertJsonPath('users.0.uuid', $a['uuid']);
        $this->getJson(self::SUB, $this->headers($a, 'A'))->assertOk();
        $this->login($user, 'B')->assertForbidden();
        $this->postJson($url, $data + ['password' => 'replacement-password'], $auth)->assertOk();
        $this->getJson(self::SUB, $this->headers($a, 'A'))->assertUnauthorized();
        $this->login($user, 'A', self::LOGIN, 'replacement-password')->assertOk()->assertJsonPath('data.uuid', $a['uuid']);
    }

    public function test_original_mode_remains_available_for_a_coordinated_rollback(): void
    {
        config(['app.device_mode' => false]);
        $user = $this->account();
        $this->login($user, 'A')->assertNotFound();
        $this->login($user, null, '/api/v1/passport/auth/login')->assertOk()->assertJsonPath('data.token', $user->token);
        $this->getJson(self::NODE)->assertJsonPath('users.0.uuid', $user->uuid);
        $this->getJson(self::SUB . '?token=' . $user->token)->assertOk();
        $web = $this->login($user, null, '/api/v1/passport/auth/login')->json('data');
        $result = $this->getJson('/api/v1/user/resetSecurity', ['Authorization' => $web['auth_data']])->assertOk();
        $this->assertStringContainsString($user->fresh()->token, $result->json('data'));
        $this->assertNotSame($user->token, $user->fresh()->token);
    }
}
