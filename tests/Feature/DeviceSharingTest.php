<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\DeviceSharingService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\DeviceTestCase;

class DeviceSharingTest extends DeviceTestCase
{
    private const A = '192.0.2.47';
    private const B = '198.51.100.7';

    private User $member;
    private array $phone;
    private int $id;
    private array $admin;
    private string $endpoint;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->member = $this->account();
        $this->phone = $this->login($this->member, 'phone')->assertOk()->json('data');
        $this->id = $this->phone['device_id'];
        $admin = $this->account(['email' => 'ops@example.org', 'is_admin' => 1]);
        $web = $this->login($admin, null, '/api/v1/passport/auth/login')->assertOk()->json('data');
        $this->admin = ['Authorization' => $web['auth_data']];
        $prefix = $this->getJson('/api/v1/user/info', $this->admin)->json('data.admin_path');
        $this->endpoint = "/api/v1/{$prefix}/user/deviceAlerts";
        DB::table('v2_server_vless')->insert(['id' => 2, 'group_id' => '[1]', 'sort' => 2]);
    }

    private function report(array $devices, int $node = 1): void
    {
        $url = "/api/v1/server/UniProxy/alive?node_type=vless&node_id={$node}&token=test-node";
        $this->postJson($url, $devices)->assertOk()->assertJsonPath('data', true);
    }

    private function scan(): void
    {
        $this->artisan('noi:device-alerts')->assertSuccessful();
    }

    private function alerts()
    {
        return $this->getJson($this->endpoint, $this->admin)->assertOk();
    }

    private function sustained(): void
    {
        foreach ([0, 60, 60] as $seconds) {
            $this->travel($seconds)->seconds();
            $this->report([$this->id => [self::A, self::B]]);
            $this->scan();
        }
    }

    public function test_sustained_overlap_is_visible_only_to_admin_and_does_not_block_access(): void
    {
        $headers = $this->headers($this->phone, 'phone');
        $this->alerts()->assertJsonPath('running', false);
        $this->getJson($this->endpoint)->assertForbidden();
        $this->getJson($this->endpoint, $headers)->assertForbidden();
        $start = now()->timestamp;
        for ($i = 0; $i < 3; $i++) {
            if ($i) $this->travel(60)->seconds();
            $this->report([$this->id => [self::A, self::B]]);
            $this->scan();
            $this->alerts()->assertJsonPath('active_count', $i === 2 ? 1 : 0);
        }
        $this->assertSame(2, Cache::get('ALIVE_IP_USER_' . $this->member->id)['alive_ip']);
        $result = $this->alerts()->assertJsonCount(1, 'data')->assertJson([
            'total' => 1, 'enabled' => true, 'running' => true, 'reporting_nodes' => 1,
            'data' => [[
                'id' => $this->id, 'email' => $this->member->email, 'active' => true,
                'since' => $start, 'last_seen_at' => $start + 120, 'ip_count' => 2,
                'nodes' => ['vless:1'], 'mixed_family' => false,
            ]],
        ])->assertDontSee($this->phone['uuid'])->assertDontSee('hwid_hash')
            ->assertDontSee(self::A)->assertDontSee(self::B);
        $this->assertStringContainsString('no-store', $result->headers->get('Cache-Control'));
        foreach (['node:vless:1', 'streaks', 'summary'] as $key) {
            $raw = serialize(Cache::get('noi:sharing:v1:' . $key));
            $this->assertStringNotContainsString(self::A, $raw);
            $this->assertStringNotContainsString($this->phone['uuid'], $raw);
        }
        $this->getJson(self::SUB, $headers)->assertOk();
        $this->getJson(self::NODE)->assertJsonPath('users.0.uuid', $this->phone['uuid']);
        $this->getJson('/api/v1/user/devices', $headers)->assertDontSee('last_seen_at')->assertDontSee('ip_count');
        $this->login($this->member, 'phone')->assertOk()->assertJsonPath('data.uuid', $this->phone['uuid']);
        $this->getJson(str_replace('/user?', '/alivelist?', self::NODE))->assertExactJson(['alive' => []]);
    }

    public function test_same_credential_across_nodes_is_detected_with_skew_and_ip_aliases_are_deduplicated(): void
    {
        $other = $this->login($this->member, 'tablet')->json('data.device_id');
        for ($i = 0; $i < 4; $i++) {
            if ($i) $this->travel(48)->seconds();
            $this->report([$this->id => [self::A . '_1', '::ffff:' . self::A], $other => [self::B . ':4567']]);
            $this->travel(12)->seconds();
            $this->report([
                $this->id => ['[2001:db8::1]:54321', '2001:0db8:0:0:0:0:0:1_2'],
                $other => [self::B . '_2'],
            ], 2);
            $this->scan();
        }
        $data = $this->alerts()->assertJsonPath('reporting_nodes', 2)->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $this->id)->assertJsonPath('data.0.ip_count', 2)
            ->assertJsonPath('data.0.mixed_family', true)->json('data.0');
        $this->assertEqualsCanonicalizing(['vless:1', 'vless:2'], $data['nodes']);
        $this->assertGreaterThanOrEqual(120, $data['last_seen_at'] - $data['since']);
    }

    public function test_a_third_address_counts_only_after_sharing_a_full_window_with_the_others(): void
    {
        $start = now()->timestamp;
        for ($i = 0; $i < 4; $i++) {
            if ($i) $this->travel(60)->seconds();
            $this->report([$this->id => $i ? [self::A, self::B, '2001:db8::1'] : [self::A, self::B]]);
            $this->scan();
            if ($i === 2) $this->alerts()->assertJsonPath('data.0.ip_count', 2)
                ->assertJsonPath('data.0.mixed_family', false);
        }
        $this->alerts()->assertJsonPath('data.0.ip_count', 3)->assertJsonPath('data.0.since', $start + 60)
            ->assertJsonPath('data.0.last_seen_at', $start + 180)->assertJsonPath('data.0.mixed_family', true);
    }

    public function test_legitimate_devices_and_duplicate_ips_do_not_trigger_alerts(): void
    {
        $other = $this->login($this->member, 'tablet')->json('data.device_id');
        for ($i = 0; $i < 5; $i++) {
            $this->report([
                $this->id => [self::A, self::A . '_123', '::ffff:' . self::A, self::A . ':8080'],
                $other => [self::B],
            ]);
            $this->report([$this->id => [self::A . '_2'], $other => [self::B . '_2']], 2);
            $this->scan();
            $this->travel(60)->seconds();
        }
        $this->alerts()->assertJsonPath('running', true)->assertJsonPath('total', 0);
        $this->assertSame([], Cache::get('noi:sharing:v1:streaks'));
    }

    public function test_handover_rotating_ips_retries_and_stale_reports_do_not_count_as_sustained_overlap(): void
    {
        $this->report([$this->id => [self::A]]);
        $this->report([$this->id => [self::B]], 2);
        for ($i = 0; $i < 4; $i++) {
            $this->scan();
            $this->scan();
            $this->travel(60)->seconds();
            $this->report([$this->id => [self::B]], 2);
        }
        for ($i = 1; $i < 7; $i++) {
            $this->report([$this->id => ['203.0.113.' . $i]]);
            $this->scan();
            $this->travel(60)->seconds();
            $this->report([$this->id => [self::B]], 2);
        }
        $this->alerts()->assertJsonCount(0, 'data');
        $this->travel(5)->minutes();
        $this->scan();
        $this->alerts()->assertJsonPath('reporting_nodes', 0)->assertJsonCount(0, 'data');
    }

    public function test_empty_report_clears_live_warning_and_recent_warning_expires(): void
    {
        $this->sustained();
        $this->alerts()->assertJsonPath('active_count', 1);
        $this->report([]);
        $this->scan();
        $this->alerts()->assertJsonPath('active_count', 0)->assertJsonPath('data.0.active', false)
            ->assertJsonPath('observed_devices', 0)->assertJsonPath('reporting_nodes', 1);
        $this->travel(5)->minutes();
        $this->alerts()->assertJsonPath('running', false)->assertJsonPath('reporting_nodes', 0);
        $this->travel(24)->hours();
        $this->scan();
        $this->alerts()->assertJsonPath('total', 0);
    }

    public function test_119_seconds_is_too_short_and_the_same_source_must_remain_present(): void
    {
        foreach ([0, 60, 59] as $seconds) {
            $this->travel($seconds)->seconds();
            $this->report([$this->id => [self::A, self::B]]);
            $this->scan();
        }
        $this->alerts()->assertJsonPath('total', 0)->assertJsonPath('observed_devices', 1);
        $this->travel(1)->second();
        $this->scan();
        $this->alerts()->assertJsonPath('total', 0);
        $this->report([$this->id => [self::A]]);
        $this->scan();
        $this->travel(60)->seconds();
        $this->report([$this->id => [self::A, self::B]]);
        $this->scan();
        $this->alerts()->assertJsonPath('total', 0);
    }

    public function test_admin_history_is_paginated_and_old_alerts_do_not_hide_live_ones(): void
    {
        $reports = [$this->id => [self::A, self::B]];
        for ($i = 2; $i <= 12; $i++) {
            $id = DB::table('v2_user_device')->insertGetId([
                'user_id' => $this->member->id, 'slot' => $i, 'name' => 'Máy ' . $i,
                'uuid' => (string) Str::uuid(), 'hwid_hash' => hash('sha256', 'test-' . $i),
            ]);
            $reports[$id] = [self::A, self::B];
        }
        foreach ([0, 60, 60] as $seconds) {
            $this->travel($seconds)->seconds();
            $this->report($reports);
            $this->scan();
        }
        $this->alerts()->assertJsonPath('total', 12)->assertJsonPath('pages', 2)
            ->assertJsonPath('active_count', 12)->assertJsonCount(10, 'data');
        $this->getJson($this->endpoint . '?page=500', $this->admin)->assertOk()
            ->assertJsonPath('page', 2)->assertJsonCount(2, 'data');
        $this->getJson($this->endpoint . '?page=0', $this->admin)->assertStatus(422);
        $this->travel(60)->seconds();
        $this->report([$id => [self::A, self::B]]);
        $this->scan();
        $this->alerts()->assertJsonPath('active_count', 1)->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.active', true)->assertJsonPath('data.1.active', false);
    }

    public function test_removing_a_node_drops_its_snapshot_and_a_busy_scanner_is_skipped(): void
    {
        $this->report([$this->id => [self::A]]);
        $this->report([$this->id => [self::B]], 2);
        $lock = Cache::lock('noi:sharing:v1:scan', 300);
        $this->assertTrue($lock->get());
        $this->scan();
        $this->assertNull(Cache::get('noi:sharing:v1:summary'));
        $lock->release();
        $this->scan();
        $this->alerts()->assertJsonPath('reporting_nodes', 2);
        DB::table('v2_server_vless')->where('id', 2)->delete();
        $this->scan();
        $this->alerts()->assertJsonPath('reporting_nodes', 1)->assertJsonPath('total', 0);
        $this->assertSame([], Cache::get('noi:sharing:v1:streaks'));
    }

    public function test_collecting_a_large_snapshot_adds_no_queries_per_device(): void
    {
        $service = new DeviceSharingService();
        $reports = array_fill(1000000000, 2500, [self::A, self::A . '_1']);
        DB::enableQueryLog();
        $service->capture('vless:1', $reports);
        $this->assertCount(0, DB::getQueryLog());
        $service->scan();
        $this->assertCount(8, DB::getQueryLog());
        DB::disableQueryLog();
        $this->alerts()->assertJsonPath('observed_devices', 2500)->assertJsonPath('total', 0);
        $this->assertSame([], Cache::get('noi:sharing:v1:streaks'));
    }

    public function test_removed_uuid_and_unknown_reports_are_ignored_even_before_next_scan(): void
    {
        $this->sustained();
        $this->alerts()->assertJsonPath('active_count', 1);
        $this->postJson(str_replace('/deviceAlerts', '/devices/remove', $this->endpoint), [
            'user_id' => $this->member->id, 'device_id' => $this->id,
        ], $this->admin)->assertOk();
        $this->alerts()->assertJsonPath('total', 0);
        $new = $this->login($this->member, 'phone')->assertOk()->json('data');
        $this->assertNotSame($this->id, $new['device_id']);
        for ($i = 0; $i < 4; $i++) {
            $this->travel(60)->seconds();
            $this->report([
                $this->id => [self::A, self::B], 777 => [self::A, self::B],
                $new['device_id'] => [self::A, 'no-ip', [], null, '0.0.0.0', '::'],
            ]);
            $this->scan();
        }
        $this->alerts()->assertJsonPath('total', 0);
        $this->getJson(self::NODE)->assertJsonPath('users.0.uuid', $new['uuid']);
    }

    public function test_two_reports_are_insufficient_and_repeated_scans_never_reuse_a_sample(): void
    {
        config(['v2board.server_push_interval' => 180]);
        $this->report([$this->id => [self::A, self::B]]);
        for ($i = 0; $i < 3; $i++) {
            $this->scan();
            $this->travel(60)->seconds();
        }
        $this->report([$this->id => [self::A, self::B]]);
        $this->scan();
        $this->scan();
        $this->alerts()->assertJsonCount(0, 'data');
        $this->travel(180)->seconds();
        $this->report([$this->id => [self::A, self::B]]);
        $this->scan();
        $this->alerts()->assertJsonPath('active_count', 1);
        $this->travel(6)->minutes();
        $this->alerts()->assertJsonPath('active_count', 0)->assertJsonPath('running', false);
    }

    public function test_monitoring_can_be_disabled_and_legacy_mode_does_not_change(): void
    {
        config(['app.device_sharing_alerts' => false]);
        $this->sustained();
        $this->alerts()->assertExactJson(['enabled' => false, 'data' => []]);
        $this->assertNull(Cache::get('noi:sharing:v1:node:vless:1'));
        $this->assertSame(2, Cache::get('ALIVE_IP_USER_' . $this->member->id)['alive_ip']);
        config(['app.device_mode' => false, 'app.device_sharing_alerts' => true]);
        $this->report([$this->member->id => [self::A]]);
        $this->scan();
        $this->getJson($this->endpoint, $this->admin)->assertNotFound();
        $this->assertNull(Cache::get('noi:sharing:v1:summary'));
        $this->assertSame(1, Cache::get('ALIVE_IP_USER_' . $this->member->id)['alive_ip']);
    }
}
