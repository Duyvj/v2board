<?php

namespace Tests\Feature;

use App\Models\UserDevice;
use Tests\DeviceTestCase;

class DefaultThemeTest extends DeviceTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['theme.default' => [
            'theme_color' => 'default', 'theme_sidebar' => 'light', 'theme_header' => 'dark',
            'background_url' => '', 'custom_html' => '<!-- original custom html -->',
        ]]);
    }

    public function test_default_theme_renders_with_the_device_extension_and_honours_branding(): void
    {
        config([
            'v2board.app_name' => 'My V2Board', 'v2board.android_download_url' => 'https://vpn.example/client.apk',
            'theme.default.theme_color' => 'green',
        ]);
        $this->get('/')->assertOk()->assertViewIs('theme::default.dashboard')
            ->assertSee('<title>My V2Board</title>', false)->assertSee("color: 'green'", false)
            ->assertSee('<!-- original custom html -->', false)
            ->assertSee('/theme/default/assets/umi.css')->assertSee('/theme/default/assets/umi.js')
            ->assertSee('/theme/default/assets/app.js')->assertSee('https://vpn.example/client.apk')
            ->assertDontSee('devices.js')->assertDontSee('/assets/admin/')
            ->assertDontSee('/noi/')->assertDontSee(config('v2board.secure_path'));
        $this->get('/' . config('v2board.secure_path'))->assertOk()->assertViewIs('admin')
            ->assertSee('/assets/admin/umi.js')->assertSee('/assets/admin/devices.js')
            ->assertDontSee('/theme/default/assets/app.js');
    }

    public function test_legacy_installations_use_the_same_stock_theme_without_device_overrides(): void
    {
        config(['app.device_mode' => false]);
        $this->get('/')->assertOk()->assertViewIs('theme::default.dashboard')
            ->assertSee('<title>V2Board</title>', false)
            ->assertSee('/theme/default/assets/umi.js')->assertDontSee('/theme/default/assets/app.js');
        $this->get('/' . config('v2board.secure_path'))->assertOk()->assertDontSee('/assets/admin/devices.js');
    }

    public function test_stock_node_status_shows_only_display_fields_to_web_sessions(): void
    {
        $user = $this->account();
        $auth = $this->login($user, null, '/api/v1/passport/auth/login')->assertOk()->json('data.auth_data');
        $headers = ['Authorization' => $auth];
        $this->getJson('/api/v1/user/server/fetch', $headers)->assertOk()
            ->assertExactJson(['data' => [['name' => 'Test', 'rate' => '1', 'is_online' => 0]]]);
        $this->getJson('/api/v1/user/getSubscribe', $headers)->assertOk()
            ->assertJsonPath('data.subscribe_url', null)->assertJsonPath('data.uuid', null)
            ->assertJsonPath('data.device_count', 0);
        $this->getJson('/api/v1/app/nodes', $headers)->assertStatus(422)->assertJsonPath('code', 'INVALID_HWID');
        $this->getJson('/api/v1/app/nodes', $headers + ['X-HWID' => 'phone'])
            ->assertForbidden()->assertJsonPath('code', 'DEVICE_LOGIN_REQUIRED');
        $this->assertSame(0, UserDevice::count());
        $phone = $this->login($user, 'phone')->assertOk()->json('data');
        $this->getJson('/api/v1/user/server/fetch', $this->headers($phone, 'phone'))
            ->assertOk()->assertJsonPath('data.0.host', 'example.org');
        $this->getJson('/api/v1/user/server/fetch', $headers)->assertOk()
            ->assertDontSee($phone['uuid'])->assertDontSee('example.org')->assertDontSee('port');
        $user->update(['expired_at' => time() - 1]);
        $this->getJson('/api/v1/user/server/fetch', $headers)->assertOk()->assertExactJson(['data' => []]);
    }

    public function test_web_dashboard_and_original_purchase_links_need_no_device_slot(): void
    {
        $user = $this->account(['plan_id' => null, 'group_id' => null, 'transfer_enable' => 0]);
        $phone = $this->login($user, 'phone')->assertOk()->json('data');
        $url = $this->postJson('/api/v1/user/getQuickLoginUrl', ['redirect' => 'plans'],
            $this->headers($phone, 'phone'))->assertOk()->json('data');
        parse_str(explode('?', parse_url($url, PHP_URL_FRAGMENT), 2)[1], $values);
        $this->assertSame('plans', $values['redirect']);
        $web = $this->getJson('/api/v1/passport/auth/token2Login?' . http_build_query($values))
            ->assertOk()->json('data.auth_data');
        $headers = ['Authorization' => $web];
        $this->getJson('/api/v1/user/comm/config', $headers)->assertOk()->assertJsonPath('data.currency', 'VND');
        foreach (['getStat', 'comm/config', 'notice/fetch', 'server/fetch', 'plan/fetch', 'order/fetch',
            'ticket/fetch', 'knowledge/fetch', 'stat/getTrafficLog', 'invite/fetch', 'invite/details'] as $path) {
            $this->getJson('/api/v1/user/' . $path, $headers)->assertOk()->assertJsonStructure(['data']);
        }
        $this->getJson('/api/v1/user/devices', $headers)->assertForbidden()
            ->assertJsonPath('code', 'DEVICE_ADMIN_REQUIRED');
        $this->getJson('/api/v1/user/info', $headers)->assertOk()->assertJsonPath('data.uuid', null)
            ->assertJsonPath('data.plan_status', 'NO_PLAN')->assertJsonPath('data.device_count', 1)
            ->assertDontSee('admin_path');
        $this->assertSame(1, UserDevice::count());
    }
}
