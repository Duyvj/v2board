<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\DeviceTestCase;

class AccountDeletionTest extends DeviceTestCase
{
    private const OWN = '/api/v1/user/deleteAccount';
    private const WEB = '/api/v1/passport/auth/deleteAccount';

    private function signedIn(User $user, string $hwid = 'phone'): array
    {
        return $this->headers($this->login($user, $hwid)->assertOk()->json('data'), $hwid);
    }

    private function order(int $userId, int $status, array $more = []): int
    {
        return DB::table('v2_order')->insertGetId($more + [
            'user_id' => $userId, 'plan_id' => 1, 'trade_no' => uniqid('T', true), 'total_amount' => 5000,
            'status' => $status, 'created_at' => time(), 'updated_at' => time(),
        ]);
    }

    public function test_the_app_erases_the_account_and_everything_personal(): void
    {
        $inviter = $this->account(['email' => 'inviter@example.org']);
        $user = $this->account(['invite_user_id' => $inviter->id]);
        $friend = $this->account(['email' => 'friend@example.org', 'invite_user_id' => $user->id]);
        $phone = $this->signedIn($user);
        $tablet = $this->signedIn($user, 'tablet');
        $web = $this->webHeaders($user);
        $friendPhone = $this->signedIn($friend, 'other');

        $paid = $this->order($user->id, 3, ['invite_user_id' => $inviter->id, 'commission_status' => 0, 'commission_balance' => 500]);
        $unpaid = $this->order($user->id, 0);
        $friendOrder = $this->order($friend->id, 3, ['invite_user_id' => $user->id]);
        foreach ([$user->id, $friend->id] as $id) {
            DB::table('v2_ticket')->insert(['id' => $id * 10, 'user_id' => $id, 'status' => 0]);
            DB::table('v2_ticket_message')->insert(['ticket_id' => $id * 10, 'user_id' => $id, 'message' => 'private']);
            DB::table('v2_invite_code')->insert(['user_id' => $id, 'code' => "C$id"]);
            DB::table('v2_stat_user')->insert(['user_id' => $id, 'u' => 1, 'd' => 1]);
        }
        DB::table('v2_mail_log')->insert([['email' => $user->email], ['email' => $friend->email]]);
        DB::table('v2_commission_log')->insert(['user_id' => $user->id, 'invite_user_id' => $inviter->id, 'get_amount' => 7]);
        DB::table('v2_commission_log')->insert(['user_id' => $friend->id, 'invite_user_id' => $user->id, 'get_amount' => 8]);

        $this->postJson(self::OWN, ['password' => self::PASSWORD], $phone)->assertOk()->assertJsonPath('data', true);

        $this->assertNull(User::find($user->id));
        foreach (['v2_user_device', 'v2_ticket', 'v2_ticket_message', 'v2_invite_code', 'v2_stat_user', 'v2_order'] as $table) {
            $this->assertSame(0, DB::table($table)->where('user_id', $user->id)->count(), $table);
        }
        foreach (['v2_ticket', 'v2_ticket_message', 'v2_invite_code', 'v2_stat_user', 'v2_user_device'] as $table) {
            $this->assertSame(1, DB::table($table)->where('user_id', $friend->id)->count(), "friend $table");
        }
        $this->assertSame([$friend->email], DB::table('v2_mail_log')->pluck('email')->all());
        foreach ([$phone, $tablet, $web] as $old) $this->getJson('/api/v1/user/info', $old)->assertStatus(401);
        $this->getJson('/api/v1/user/info', $friendPhone)->assertOk();
        $this->login($user, 'phone')->assertStatus(500);

        // Bookkeeping and the inviter's commission survive without the customer.
        $kept = DB::table('v2_order')->find($paid);
        $this->assertSame([0, 3, $inviter->id, 5000], [(int)$kept->user_id, (int)$kept->status, (int)$kept->invite_user_id, (int)$kept->total_amount]);
        $this->assertSame(2, (int)DB::table('v2_order')->find($unpaid)->status);
        $this->assertNull(DB::table('v2_order')->find($friendOrder)->invite_user_id);
        $this->assertNull($friend->fresh()->invite_user_id);
        $this->assertSame(15, (int)DB::table('v2_commission_log')->sum('get_amount'));
        $this->assertSame(0, DB::table('v2_commission_log')->where('user_id', $user->id)->orWhere('invite_user_id', $user->id)->count());

        DB::table('v2_order')->where('id', $paid)->update(['updated_at' => time() - 4 * 86400]);
        $this->artisan('check:commission');
        $this->assertSame(500, (int)$inviter->fresh()->commission_balance);
    }

    public function test_deleting_needs_the_password_and_shares_the_login_limit(): void
    {
        config(['v2board.password_limit_count' => 2]);
        $user = $this->account();
        $phone = $this->signedIn($user);
        $this->postJson(self::OWN, ['password' => self::PASSWORD])->assertStatus(401);
        $this->postJson(self::OWN, [], $phone)->assertStatus(422);
        $this->postJson(self::OWN, ['password' => ['x']], $phone)->assertStatus(422);
        $this->postJson(self::OWN, ['password' => 'wrong-password'], $phone)->assertStatus(500);
        $this->postJson(self::WEB, ['email' => $user->email, 'password' => 'wrong-password'])->assertStatus(500);
        $this->postJson(self::WEB, ['email' => $user->email, 'password' => self::PASSWORD])->assertStatus(500);
        $this->login($user, 'phone')->assertStatus(500);
        $this->assertNotNull(User::find($user->id));
    }

    public function test_a_session_can_only_delete_its_own_account(): void
    {
        $user = $this->account();
        $other = $this->account(['email' => 'other@example.org']);
        $this->postJson(self::OWN, ['password' => self::PASSWORD, 'email' => $other->email, 'id' => $other->id,
            'user' => ['email' => $other->email, 'id' => $other->id]], $this->signedIn($user))->assertOk();
        $this->assertNull(User::find($user->id));
        $this->assertNotNull(User::find($other->id));
    }

    public function test_the_public_page_works_without_the_app(): void
    {
        $user = $this->account();
        $this->get('/delete-account')->assertOk()->assertSee('Xóa tài khoản')->assertDontSee('180 ngày')
            ->assertHeader('X-Frame-Options', 'DENY');
        config(['v2board.try_out_plan_id' => 1]);
        $this->get('/delete-account')->assertSee('180 ngày');
        $this->postJson(self::WEB, ['email' => $user->email, 'password' => self::PASSWORD])->assertOk();
        $this->assertNull(User::find($user->id));
    }

    public function test_staff_banned_and_processing_accounts_are_kept(): void
    {
        foreach ([['is_admin' => 1], ['is_staff' => 1], ['banned' => 1]] as $i => $flags) {
            $user = $this->account($flags + ['email' => "keep$i@example.org"]);
            $this->assertGreaterThanOrEqual(400, $this->postJson(self::WEB,
                ['email' => $user->email, 'password' => self::PASSWORD])->status());
            $this->assertNotNull(User::find($user->id));
        }
        $user = $this->account();
        $phone = $this->signedIn($user);
        $order = $this->order($user->id, 1);
        $this->postJson(self::OWN, ['password' => self::PASSWORD], $phone)->assertStatus(409)
            ->assertJsonPath('code', 'ORDER_PROCESSING');
        $this->getJson('/api/v1/user/info', $phone)->assertOk();
        $this->assertSame($user->id, (int)DB::table('v2_order')->find($order)->user_id);
    }

    public function test_registering_again_does_not_renew_the_trial(): void
    {
        config(['v2board.try_out_plan_id' => 1]);
        $register = fn(string $email) => $this->postJson('/api/v1/app/register',
            ['email' => $email, 'password' => self::PASSWORD], ['X-HWID' => 'phone'])->assertOk()->json('data');
        $first = $register('trial@example.org');
        $this->assertTrue($first['has_plan']);
        $this->postJson(self::OWN, ['password' => self::PASSWORD], $this->headers($first, 'phone'))->assertOk();
        $this->assertFalse($register('Trial@example.org')['has_plan']);
        $this->assertTrue($register('someone@example.org')['has_plan']);
    }
}
