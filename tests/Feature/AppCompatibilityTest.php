<?php

namespace Tests\Feature;

use App\Jobs\SendEmailJob;
use App\Models\InviteCode;
use App\Models\User;
use App\Utils\CacheKey;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\DeviceTestCase;

class AppCompatibilityTest extends DeviceTestCase
{
    private function outbounds(array $node): array
    {
        DB::table('v2_server_vless')->where('id', 1)->update(array_map(
            fn($value) => is_array($value) ? json_encode($value) : $value, $node));
        static $number = 0;
        $email = 'node' . ++$number . '@example.org';
        $session = $this->login($this->account(['email' => $email]), 'A')->assertOk()->json('data');
        return array_column($this->getJson('/api/v1/app/nodes', $this->headers($session, 'A'))
            ->assertOk()->json('data'), 'outbound');
    }

    public function test_xhttp_and_httpupgrade_options_reach_the_app(): void
    {
        $tls = ['tls' => 1, 'tls_settings' => ['server_name' => 'example.org']];
        $this->assertSame([
            'type' => 'xhttp', 'path' => '/x', 'host' => 'cdn.example.org', 'mode' => 'packet-up', 'x_padding_bytes' => '100-1000',
        ], $this->outbounds($tls + ['network' => 'xhttp', 'network_settings' => [
            'path' => '/x', 'host' => 'cdn.example.org', 'mode' => 'packet-up',
            'extra' => ['xPaddingBytes' => '100-1000', 'noSSEHeader' => true, 'xmux' => ['maxConcurrency' => '16']],
        ]])[0]['transport']);
        $this->assertSame(['type' => 'xhttp', 'path' => '/', 'mode' => 'auto'],
            $this->outbounds(['network' => 'xhttp', 'network_settings' => null])[0]['transport']);
        $this->assertSame(['type' => 'httpupgrade', 'path' => '/up', 'host' => 'cdn.example.org'],
            $this->outbounds(['network' => 'httpupgrade', 'network_settings' => [
                'path' => '/up', 'host' => 'cdn.example.org',
            ]])[0]['transport']);
    }

    public function test_nodes_the_app_cannot_use_are_hidden_instead_of_sent_as_plain_tcp(): void
    {
        $this->assertCount(1, $this->outbounds(['network' => 'tcp']));
        $this->assertSame([], $this->outbounds(['network' => 'kcp']));
        $this->assertSame([], $this->outbounds(['network' => 'xhttp', 'network_settings' => [
            'extra' => ['downloadSettings' => ['address' => 'other.example.org']],
        ]]));
        $this->assertSame([], $this->outbounds(['network' => 'tcp', 'network_settings' => null,
            'encryption' => 'mlkem768x25519plus', 'encryption_settings' => ['mode' => 'native', 'rtt' => '1rtt', 'password' => 'x']]));
    }

    public function test_the_app_can_register_with_an_email_code_and_an_invitation(): void
    {
        Bus::fake([SendEmailJob::class]);
        config(['v2board.email_verify' => 1, 'v2board.invite_force' => 1]);
        $hwid = ['X-HWID' => 'phone', 'Content-Language' => 'vi-VN'];
        $this->getJson('/api/v1/guest/comm/config', $hwid)->assertOk()
            ->assertJsonPath('data.is_email_verify', 1)->assertJsonPath('data.is_invite_force', 1)
            ->assertJsonPath('data.is_recaptcha', 0);
        $owner = $this->account();
        InviteCode::forceCreate(['user_id' => $owner->id, 'code' => 'INVITE1', 'status' => 0]);
        $email = 'new@example.org';
        $this->postJson('/api/v1/passport/comm/sendEmailVerify', ['email' => $email, 'isforget' => 0], $hwid)->assertOk();
        $code = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $email));
        Bus::assertDispatched(SendEmailJob::class);
        $fields = ['email' => $email, 'password' => self::PASSWORD, 'device_name' => 'Pixel'];
        $this->postJson('/api/v1/app/register', $fields + ['invite_code' => 'INVITE1', 'email_code' => '000000'], $hwid)
            ->assertStatus(500);
        $this->postJson('/api/v1/app/register', $fields + ['invite_code' => 'INVITE1', 'email_code' => $code], $hwid)
            ->assertOk()->assertJsonPath('data.device_count', 1);
        $this->assertSame($owner->id, (int)User::where('email', $email)->value('invite_user_id'));
    }
}
