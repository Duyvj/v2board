<?php

namespace App\Services;

use App\Models\CommissionLog;
use App\Models\InviteCode;
use App\Models\MailLog;
use App\Models\Order;
use App\Models\StatUser;
use App\Models\Ticket;
use App\Models\TicketMessage;
use App\Models\User;
use App\Models\UserDevice;
use App\Utils\CacheKey;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Lets customers erase their own account after they confirm the password. */
class AccountDeletionService
{
    private const TRIAL_BLOCK_DAYS = 180;

    // The caller has just checked the password of this account.
    public function erase(User $confirmed): void
    {
        DB::transaction(function () use ($confirmed) {
            $user = User::lockForUpdate()->find($confirmed->id);
            if (!$user || $user->password !== $confirmed->password) {
                abort(403, __('Incorrect email or password'));
            }
            if ($user->is_admin || $user->is_staff) {
                DeviceService::fail(403, 'ACCOUNT_PROTECTED', 'Không thể tự xóa tài khoản quản trị hoặc nhân viên.');
            }
            $orders = Order::where('user_id', $user->id);
            // A paid order is still being applied to this account by the queue.
            if ((clone $orders)->lockForUpdate()->get(['id', 'status'])->contains('status', 1)) {
                DeviceService::fail(409, 'ORDER_PROCESSING', 'Có đơn hàng đang được xử lý. Vui lòng thử lại sau vài phút.');
            }

            (new AuthService($user))->removeAllSession();

            // Transactions stay for bookkeeping, refunds and the inviter's pending
            // commission, but no longer point to a person.
            (clone $orders)->where('status', 0)->update(['status' => 2]);
            $orders->update(['user_id' => 0]);
            Order::where('invite_user_id', $user->id)->update(['invite_user_id' => null]);
            CommissionLog::where('user_id', $user->id)->update(['user_id' => 0]);
            CommissionLog::where('invite_user_id', $user->id)->update(['invite_user_id' => 0]);

            TicketMessage::whereIn('ticket_id', Ticket::where('user_id', $user->id)->select('id'))->delete();
            Ticket::where('user_id', $user->id)->delete();
            InviteCode::where('user_id', $user->id)->delete();
            User::where('invite_user_id', $user->id)->update(['invite_user_id' => null]);
            StatUser::where('user_id', $user->id)->delete();
            MailLog::where('email', $user->email)->delete();
            UserDevice::where('user_id', $user->id)->delete();
            $user->delete();
        });
        // Otherwise deleting and registering again would renew the free trial forever.
        if ((int)config('v2board.try_out_plan_id', 0)) {
            Cache::put(self::trialKey($confirmed->email), 1, now()->addDays(self::TRIAL_BLOCK_DAYS));
        }
    }

    public static function trialUsed(string $email): bool
    {
        return Cache::has(self::trialKey($email));
    }

    private static function trialKey(string $email): string
    {
        return CacheKey::get('DELETED_ACCOUNT_TRIAL', hash_hmac('sha256', strtolower(trim($email)), config('app.key')));
    }
}
