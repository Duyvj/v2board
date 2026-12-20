<?php

namespace Tests\Feature;

use App\Models\UserDevice;
use App\Services\AuthService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\DeviceTestCase;

class DevicePermissionsTest extends DeviceTestCase
{
    public function test_admin_login_is_separate_from_customer_sessions_and_purchase_links(): void
    {
        $login = $this->adminUrl('auth/login');
        $member = $this->account();
        $staff = $this->account(['email' => 'staff@example.org', 'is_staff' => 1]);
        foreach ([$member, $staff] as $user) {
            $this->postJson($login, ['email' => $user->email, 'password' => self::PASSWORD,
                'is_admin' => true, 'admin_session' => true])->assertForbidden()
                ->assertJsonPath('code', 'ADMIN_LOGIN_REQUIRED')->assertDontSee('auth_data');
            $this->assertSame([], (new AuthService($user))->getSessions());
        }
        $admin = $this->account(['email' => 'owner@example.org', 'is_admin' => 1]);
        $this->login($admin, 'phone', $login)->assertForbidden()->assertDontSee('auth_data');
        $this->assertSame(0, UserDevice::count());
        $panel = $this->adminHeaders($admin);
        $customer = $this->webHeaders($admin);
        $mobile = $this->headers($this->login($admin, 'phone')->assertOk()->assertJsonPath('data.is_admin', 0)
            ->json('data'), 'phone');
        $unprivileged = [$customer, $mobile];
        foreach (['user/getQuickLoginUrl', 'passport/auth/getQuickLoginUrl'] as $path) {
            $code = $this->purchaseCode($mobile, $path);
            $token = $this->postJson('/api/v1/passport/auth/token2Login', [
                'verify' => $code, 'admin_session' => true, 'redirect' => 'devices',
            ])->assertOk()->assertJsonPath('data.is_admin', 0)->json('data.auth_data');
            $unprivileged[] = ['Authorization' => $token];
        }
        $params = ['email' => $admin->email, 'id' => $admin->id, 'admin_session' => true];
        foreach ($unprivileged as $session) {
            $this->getJson('/api/v1/user/checkLogin', $session)->assertExactJson(['data' => ['is_login' => true]]);
            $this->postJson($this->adminUrl('user/devices'), $params, $session)->assertForbidden();
            $this->postJson($this->adminUrl('user/resetSecret'), $params, $session)->assertForbidden();
            $this->getJson($this->adminUrl('user/fetch'), $session)->assertForbidden();
            $this->getJson($this->adminUrl('user/deviceAlerts'), $session)->assertForbidden();
        }
        $this->getJson('/api/v1/user/checkLogin', $panel)->assertJsonPath('data.is_admin', true);
        $this->postJson($this->adminUrl('user/devices'), $params, $panel)->assertOk()->assertJsonCount(1, 'data');
        $this->postJson('/api/v1/user/logout', [], $panel)->assertOk();
        $this->postJson($this->adminUrl('user/devices'), $params, $panel)->assertForbidden();
        $this->getJson('/api/v1/user/info', $customer)->assertOk();
        $this->getJson(self::SUB, $mobile)->assertOk();
    }

    public function test_customer_cannot_end_protected_sessions_and_removal_cancels_unused_links(): void
    {
        $owner = $this->account(['is_admin' => 1]);
        $panel = $this->adminHeaders($owner);
        $phone = $this->login($owner, 'phone')->assertOk()->json('data');
        $mobile = $this->headers($phone, 'phone');
        $protected = array_keys((new AuthService($owner))->getSessions());
        $this->assertCount(2, $protected);
        $web = $this->webHeaders($owner);
        $sessions = $this->getJson('/api/v1/user/getActiveSession', $web)->assertOk()
            ->assertJsonCount(1, 'data')->json('data');
        foreach ($protected as $id) {
            $this->assertArrayNotHasKey($id, $sessions);
            $this->postJson('/api/v1/user/removeActiveSession', ['session_id' => $id], $web)
                ->assertForbidden()->assertJsonPath('code', 'DEVICE_ADMIN_REQUIRED');
        }
        $code = $this->purchaseCode($mobile);
        $this->postJson($this->adminUrl('user/devices/remove'), [
            'user_id' => $owner->id, 'device_id' => $phone['device_id'],
        ], $panel)->assertOk();
        $this->postJson('/api/v1/passport/auth/token2Login', ['verify' => $code])
            ->assertStatus(500)->assertDontSee('auth_data');
        $this->getJson('/api/v1/user/info', $web)->assertOk()->assertJsonPath('data.device_count', 0);
        $this->getJson(self::SUB, $mobile)->assertUnauthorized();
    }

    public function test_admin_table_uses_enrolments_and_the_effective_limit_instead_of_live_ips(): void
    {
        $admin = $this->account(['email' => 'ops@example.org', 'is_admin' => 1]);
        $headers = $this->adminHeaders($admin);
        $free = $this->account(['plan_id' => null, 'device_limit' => 20]);
        $paid = $this->account(['email' => 'paid@example.org', 'device_limit' => null]);
        $unlimited = $this->account(['email' => 'unlimited@example.org', 'device_limit' => 0]);
        $this->login($free, 'f')->assertOk();
        $device = $this->login($paid, 'a')->assertOk()->json('data');
        $this->login($paid, 'b')->assertOk();
        Cache::put('ALIVE_IP_USER_' . $paid->id, ['alive_ip' => 10], 60);
        $url = $this->adminUrl('user/fetch') . '?sort=device_count&sort_type=DESC';
        $accounts = collect($this->getJson($url, $headers)->assertOk()->assertJsonPath('data.0.id', $paid->id)
            ->assertDontSee('password')->assertDontSee($paid->token)->assertDontSee($paid->uuid)
            ->assertDontSee('alive_ip')->assertDontSee('hwid_hash')->json('data'))->keyBy('id');
        foreach ([[$free, 1, 1], [$paid, 2, 2], [$unlimited, 0, null]] as [$user, $count, $limit]) {
            $this->assertSame($count, $accounts[$user->id]['device_count']);
            $this->assertSame($limit, $accounts[$user->id]['effective_device_limit']);
            $this->assertSame($user->device_limit, $accounts[$user->id]['device_limit']);
        }
        $this->postJson($this->adminUrl('user/devices/remove'), [
            'user_id' => $paid->id, 'device_id' => $device['device_id'],
        ], $headers)->assertOk();
        $this->getJson($url, $headers)->assertOk()->assertJsonFragment(['email' => $paid->email, 'device_count' => 1]);
        $this->getJson($this->adminUrl('user/getUserInfoById') . '?id=' . $paid->id, $headers)
            ->assertOk()->assertJsonPath('data.device_limit', null)->assertDontSee('password')->assertDontSee($paid->token);
    }

    public function test_admin_user_sort_is_limited_to_known_columns(): void
    {
        $admin = $this->account(['email' => 'sort-admin@example.org', 'is_admin' => 1]);
        $headers = $this->adminHeaders($admin);
        $response = $this->getJson($this->adminUrl('user/fetch') . '?sort=id%20DESC%2Cemail', $headers)
            ->assertOk();
        $this->assertNotEmpty($response->json('data'));
    }

    public function test_user_guides_and_quick_login_do_not_expose_or_accept_legacy_tokens(): void
    {
        $owner = $this->account(['token' => str_repeat('a', 32)]);
        $id = DB::table('v2_knowledge')->insertGetId(['show' => 1, 'language' => 'vi-VN', 'title' => 'Sample',
            'body' => 'VPN {{subscribeUrl}} {{subscribeToken}} {{urlEncodeSubscribeUrl}} {{safeBase64SubscribeUrl}}']);
        $this->getJson('/api/v1/user/knowledge/fetch?id=' . $id, $this->webHeaders($owner))->assertOk()
            ->assertDontSee($owner->token)->assertDontSee('client/subscribe');
        foreach ([['verify' => 'invalid'], ['verify' => []], ['token' => []], ['redirect' => ['plans']]] as $fields) {
            $this->postJson('/api/v1/passport/auth/token2Login', $fields)
                ->assertUnprocessable()->assertDontSee('auth_data');
        }
        $this->postJson('/api/v1/passport/auth/token2Login', ['verify' => $owner->token])
            ->assertStatus(500)->assertDontSee('auth_data');
    }

    public function test_web_and_app_members_cannot_view_edit_or_release_devices_even_on_their_own_account(): void
    {
        $member = $this->account(['device_limit' => 1]);
        $other = $this->account(['email' => 'other@example.org']);
        $phone = $this->login($member, 'phone')->assertOk()->json('data');
        $second = $this->login($other, 'tablet')->assertOk()->json('data');
        $staff = $this->account(['email' => 'staff@example.org', 'is_staff' => 1]);
        $web = $this->webHeaders($member);
        $app = $this->headers($phone, 'phone');
        foreach ([$web, $app, $this->webHeaders($staff)] as $headers) {
            $this->getJson('/api/v1/user/devices', $headers)->assertForbidden()
                ->assertJsonPath('code', 'DEVICE_ADMIN_REQUIRED')->assertJsonPath('data', []);
            $this->getJson('/api/v1/user/resetSecurity', $headers)->assertForbidden()
                ->assertJsonPath('code', 'DEVICE_ADMIN_REQUIRED');
            $this->getJson($this->adminUrl('user/deviceAlerts'), $headers)->assertForbidden();
            $this->getJson('/api/v1/user/info', $headers)->assertOk()->assertDontSee('admin_path');
            $this->getJson('/api/v1/user/getActiveSession', $headers)->assertOk()->assertDontSee('device_id');
            foreach ([[$member, $phone], [$other, $second]] as [$target, $device]) {
                // A forged admin flag and user ID are just ordinary request input.
                $payload = ['user_id' => $target->id, 'email' => $target->email, 'device_id' => $device['device_id'],
                    'id' => $target->id, 'is_admin' => 1, 'v2board_admin' => true, 'user' => ['is_admin' => 1]];
                $this->postJson('/api/v1/user/devices/remove', $payload, $headers)
                    ->assertForbidden()->assertJsonPath('code', 'DEVICE_ADMIN_REQUIRED');
                foreach (['user/devices', 'user/devices/remove', 'user/resetSecret', 'user/update'] as $path) {
                    $this->postJson($this->adminUrl($path), $payload, $headers)->assertForbidden();
                }
            }
        }
        $this->getJson(self::SUB, $app)->assertOk();
        $this->getJson(self::SUB, $this->headers($second, 'tablet'))->assertOk();
        $this->login($member, 'replacement')->assertForbidden()->assertJsonPath('code', 'DEVICE_LIMIT_EXCEEDED');
        $this->assertSame($member->token, $member->fresh()->token);
        $this->assertSame($member->uuid, $member->fresh()->uuid);
        $this->assertSame(2, UserDevice::whereNotNull('slot')->count());
        $this->assertSame($phone['uuid'], UserDevice::findOrFail($phone['device_id'])->uuid);
        $this->assertSame($second['uuid'], UserDevice::findOrFail($second['device_id'])->uuid);
    }

    public function test_only_an_active_admin_web_session_can_manage_devices(): void
    {
        $owner = $this->account(['device_limit' => 1]);
        $phone = $this->login($owner, 'A')->json('data');
        $admin = $this->account(['email' => 'admin@example.org', 'is_admin' => 1]);
        $web = $this->adminHeaders($admin);
        $mobile = $this->headers($this->login($admin, 'admin-app')->json('data'), 'admin-app');
        $find = $this->adminUrl('user/devices');
        $params = ['id' => $owner->id, 'email' => $owner->email, 'user_id' => $owner->id, 'device_id' => $phone['device_id']];
        $this->postJson($find, $params, $web)->assertOk()->assertJsonPath('data.0.id', $phone['device_id']);
        $this->getJson('/api/v1/user/info', $web)->assertOk()->assertDontSee('admin_path');
        $this->postJson('/api/v1/user/devices/remove', $params, $web)->assertForbidden();
        $admin->update(['is_admin' => 0]);
        foreach ([$web, []] as $headers) {
            $this->postJson($find, $params, $headers)->assertForbidden();
            $this->postJson($find . '/remove', $params, $headers)->assertForbidden();
            $this->getJson($this->adminUrl('user/deviceAlerts'), $headers)->assertForbidden();
            $this->postJson($this->adminUrl('user/resetSecret'), $params, $headers)->assertForbidden();
        }
        $admin->update(['is_admin' => 1]);
        foreach (['user/devices', 'user/devices/remove', 'user/resetSecret'] as $path) {
            $this->postJson($this->adminUrl($path), $params, $mobile)->assertForbidden();
        }
        $this->getJson($this->adminUrl('user/deviceAlerts'), $mobile)->assertForbidden();
        $this->getJson(self::SUB, $this->headers($phone, 'A'))->assertOk();
        $this->postJson($find . '/remove', $params, $web)->assertOk();
        $this->getJson(self::SUB, $this->headers($phone, 'A'))->assertUnauthorized();
        $this->postJson($find . '/remove', $params, $web)->assertNotFound();
        $this->login($owner, 'new-phone')->assertOk()->assertJsonPath('data.device_count', 1);
    }

    public function test_old_android_client_loads_empty_list_and_cannot_remove_or_rename_a_machine(): void
    {
        $owner = $this->account(['device_limit' => 1]);
        $params = ['email' => $owner->email, 'password' => self::PASSWORD];
        $phone = $this->postJson(self::LOGIN, $params + ['device_name' => 'Điện thoại A'],
            ['X-HWID' => 'phone-A'])->assertOk()->json('data');
        $client = ['User-Agent' => 'NoiVPN/1.0.0 Android'];
        $headers = $this->headers($phone, 'phone-A') + $client;
        $this->getJson('/api/v1/user/devices', $headers)->assertOk()->assertExactJson(['data' => []]);
        $this->getJson('/api/v1/user/devices', $this->webHeaders($owner) + $client)->assertForbidden();
        $this->postJson('/api/v1/user/devices/remove', ['device_id' => $phone['device_id']], $headers)->assertForbidden();
        $this->getJson('/api/v1/user/resetSecurity', $headers)->assertForbidden();
        $this->getJson('/api/v1/user/getSubscribe', $headers)->assertOk()
            ->assertJsonPath('data.device_count', 1)->assertJsonPath('data.uuid', $phone['uuid']);
        $this->getJson('/api/v1/app/nodes', $headers)->assertOk();
        $this->postJson(self::LOGIN, $params + ['device_name' => 'Tên đã sửa'], ['X-HWID' => 'phone-A'])
            ->assertOk()->assertJsonPath('data.uuid', $phone['uuid']);
        $this->assertSame('Điện thoại A', UserDevice::findOrFail($phone['device_id'])->name);
        $this->login($owner, 'phone-B')->assertForbidden()->assertJsonPath('code', 'DEVICE_LIMIT_EXCEEDED');
    }
}
