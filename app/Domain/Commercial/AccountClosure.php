<?php

namespace App\Domain\Commercial;

use App\Models\ClientApiKey;
use App\Models\User;
use App\Notifications\CommercialNotice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AccountClosure
{
    public function __construct(private CreditLedger $ledger, private RecurringSubscriptions $billing, private CommercialAccounts $accounts) {}

    public function close(User $user, string $actor, string $reason, bool $delete, bool $notify = true): void
    {
        DB::transaction(function () use ($user, $actor, $reason, $delete, $notify) {
            $target = User::lockForUpdate()->findOrFail($user->getKey());
            abort_if($target->commercial_closed_at || $target->isOwner(), 422);
            $id = $target->getKey();
            $now = now('UTC');
            Emergency::issue($id, 'CLOSE_ACCOUNT', 'ACCOUNT_CLOSED', $actor, source: 'closure');
            Emergency::issue($id, 'CANCEL_MANAGED_ORDERS', 'ACCOUNT_CLOSED', $actor, source: 'closure');
            $this->billing->cancel($target, true);
            $balance = $this->ledger->balance($target);
            DB::table('commercial_closures')->insert(['user_id' => $id, 'closed_at' => $now, 'purge_after' => $delete ? $now : null]);
            if ($balance) {
                $this->ledger->forfeit($target, $actor);
            }
            $target->forceFill(['commercial_closed_at' => $now, 'suspended_at' => $now,
                'remember_token' => Str::random(60), 'api_key' => null])->save();
            ClientApiKey::where('user_id', $id)->whereNull('revoked_at')->update(['revoked_at' => $now, 'emergency_until' => $now->copy()->addDays(7)]);
            $target->subscriptions()->update(['active' => false]);
            app(MarketSlots::class)->retain($target, []);
            DB::table('commercial_market_access')->where('user_id', $id)->update(['state' => 'stopped', 'instance_id' => null]);
            DB::table('commercial_payment_agreements')->where('user_id', $id)->update(['status' => 'closed']);
            DB::table('commercial_payment_attempts')->where('user_id', $id)->update(['next_attempt_at' => null]);
            DB::table('commercial_payment_checkouts')->where('user_id', $id)->whereIn('status', ['prepared', 'pending'])->update(['status' => 'cancelled']);
            $this->accounts->event($target, $delete ? 'account.deletion_requested' : 'account.closed',
                ['reason' => $reason, 'forfeited' => $balance, 'orders_acknowledged' => $delete, 'notify' => $notify], $actor);
            if ($notify) {
                CommercialNotice::sendSafely($target, 'Account permanently closed', 'Recurring billing has stopped. Remaining credits were forfeited. Open orders may still execute. Trademinator no longer controls them. Manage them directly at your exchanges.');
            }
        }, 3);
    }

    public function purge(): void
    {
        DB::table('commercial_closures')->whereNull('purged_at')->where('purge_after', '<=', now('UTC'))
            ->chunkById(50, function ($rows) {
                foreach ($rows as $row) {
                    DB::transaction(function () use ($row) {
                        $user = User::lockForUpdate()->findOrFail($row->user_id);
                        if (! $user->commercial_closed_at) {
                            return;
                        }
                        $user->exchangeCredentials()->delete();
                        $user->notifications()->delete();
                        DB::table('commercial_coverage_states')->where('user_id', $row->user_id)->delete();
                        DB::table('commercial_notice_preferences')->where('user_id', $row->user_id)->delete();
                        $user->forceFill(['name' => 'Deleted account', 'email' => $row->user_id.'@deleted.invalid',
                            'email_verified_at' => null, 'password' => bcrypt(Str::random(64))])->save();
                        DB::table('commercial_closures')->where('user_id', $row->user_id)->update(['purged_at' => now('UTC')]);
                    });
                }
            }, 'user_id');
    }
}
