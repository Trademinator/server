<?php

namespace App\Domain\Commercial\Billing;

use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\Emergency;
use App\Domain\Commercial\RecurringSubscriptions;
use App\Jobs\ReconcileCommercialFinance;
use App\Models\ClientApiKey;
use App\Models\User;
use App\Notifications\CommercialNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class Disputes
{
    public function __construct(private readonly CommercialAccounts $accounts, private readonly RecurringSubscriptions $subscriptions) {}

    public function apply(User $user, object $purchase, array $receipt, array $disputes): void
    {
        $this->accounts->locked($user, function () use ($user, $purchase, $receipt, $disputes): void {
            foreach ($disputes as $dispute) {
                $id = hash('sha256', $receipt['provider'].':'.$receipt['environment'].':'.$dispute['reference']);
                $previous = DB::table('commercial_disputes')->where('id', $id)->first();
                if ($previous && $previous->purchase_id === $purchase->id && $previous->user_id === $user->getKey() && $previous->status === $dispute['status']) {
                    if ($previous->status === 'active') {
                        $this->freeze($user);
                    }
                    if ($previous->status === 'buyer_won') {
                        $this->close($user);
                    }

                    continue;
                }
                if ($previous?->status === $dispute['status'] || ($previous && $previous->status !== 'active' && $dispute['status'] === 'active')) {
                    continue;
                }
                DB::table('commercial_disputes')->updateOrInsert(['id' => $id], ['user_id' => $user->getKey(), 'purchase_id' => $purchase->id,
                    'provider' => $receipt['provider'], 'environment' => $receipt['environment'], 'reference' => $dispute['reference'],
                    'status' => $dispute['status'], 'evidence' => json_encode($dispute, JSON_THROW_ON_ERROR),
                    'created_at' => $previous?->created_at ?? now('UTC'), 'updated_at' => now('UTC')]);
                $this->accounts->event($user, 'dispute.'.$dispute['status'], ['dispute_id' => $id, 'evidence' => $dispute]);
                if ($dispute['status'] === 'active') {
                    $this->freeze($user);
                } elseif ($dispute['status'] === 'buyer_won') {
                    $this->close($user);
                }
            }
            if (! DB::table('commercial_disputes')->where('user_id', $user->getKey())->where('status', 'active')->exists()) {
                $this->restore($user);
            }
        });
    }

    private function freeze(User $user): void
    {
        $user = $user->fresh();
        $hold = DB::table('commercial_dispute_holds')->where('user_id', $user->getKey())->first();
        if ($user->commercial_closed_at) {
            return;
        }
        if ($hold && ! $hold->resolved_at) {
            if (! $user->suspended_at) {
                DB::table('users')->where('user_id', $user->getKey())->update(['suspended_at' => now('UTC')]);
            }
            foreach (Emergency::missingDisputeControls($user->getKey()) as $action) {
                Emergency::issue($user->getKey(), $action, 'PAYMENT_DISPUTE_OPENED', source: 'dispute');
            }

            return;
        }
        Emergency::suspend($user->getKey(), 'PAYMENT_DISPUTE_OPENED', 'dispute');
        $agreement = DB::table('commercial_payment_agreements')->where('user_id', $user->getKey())->where('status', 'active')->first();
        DB::table('commercial_dispute_holds')->updateOrInsert(['user_id' => $user->getKey()], [
            'prior_suspended_at' => $user->suspended_at, 'agreement_id' => $agreement?->id, 'held_at' => now('UTC'), 'resolved_at' => null,
        ]);
        DB::table('users')->where('user_id', $user->getKey())->update(['suspended_at' => $user->suspended_at ?? now('UTC')]);
        DB::table('commercial_payment_agreements')->where('user_id', $user->getKey())->where('status', 'active')->update(['status' => 'dispute_hold']);
        $this->notice($user, 'Payment dispute: service suspended', 'All Trademinator service and recurring billing are suspended during the dispute. Credits are frozen. Connected Clients have been instructed to cancel Trademinator-managed spot orders. Verify open orders directly with your exchanges because offline Clients cannot cancel them.');
    }

    private function restore(User $user): void
    {
        $user = $user->fresh();
        $hold = DB::table('commercial_dispute_holds')->where('user_id', $user->getKey())->first();
        if (! $hold || $hold->resolved_at || $user->commercial_closed_at) {
            return;
        }
        Emergency::release($user->getKey(), 'dispute');
        if ($hold->prior_suspended_at === null) {
            DB::table('users')->where('user_id', $user->getKey())->where('suspended_at', $hold->held_at)->update(['suspended_at' => null]);
        }
        if (! $user->fresh()->suspended_at) {
            DB::table('commercial_payment_agreements')->where('id', $hold->agreement_id)->where('status', 'dispute_hold')->update(['status' => 'active']);
            $subscription = $this->subscriptions->current($user);
            if ($subscription?->status === 'active' && $subscription->anniversary_at) {
                $anchor = CarbonImmutable::parse($subscription->anniversary_at, 'UTC');
                $next = CarbonImmutable::now('UTC')->startOfMonth();
                $next = $next->day(min($anchor->day, $next->daysInMonth))->setTime($anchor->hour, $anchor->minute, $anchor->second);
                if ($next->isPast()) {
                    $next = $next->startOfMonth()->addMonth();
                    $next = $next->day(min($anchor->day, $next->daysInMonth))->setTime($anchor->hour, $anchor->minute, $anchor->second);
                }
                DB::table('commercial_recurring_subscriptions')->where('id', $subscription->id)->update(['next_renewal_at' => $next]);
            }
        }
        DB::table('commercial_dispute_holds')->where('user_id', $user->getKey())->update(['resolved_at' => now('UTC')]);
        $this->notice($user, 'Payment dispute resolved', 'The dispute was resolved in OKay Inc.’s favour. The dispute hold has been released. Any separate account restriction still applies.');
    }

    private function close(User $user): void
    {
        if ($user->fresh()->commercial_closed_at) {
            return;
        }
        Emergency::issue($user->getKey(), 'CLOSE_ACCOUNT', 'PAYMENT_DISPUTE_CUSTOMER_WON', source: 'closure');
        Emergency::issue($user->getKey(), 'CANCEL_MANAGED_ORDERS', 'PAYMENT_DISPUTE_CUSTOMER_WON', source: 'closure');
        $this->subscriptions->cancel($user);
        DB::table('users')->where('user_id', $user->getKey())->update(['commercial_closed_at' => now('UTC'), 'suspended_at' => now('UTC'),
            'remember_token' => Str::random(60), 'api_key' => null]);
        ClientApiKey::where('user_id', $user->getKey())->whereNull('revoked_at')->update(['revoked_at' => now('UTC'), 'emergency_until' => now()->addDays(7)]);
        DB::table('commercial_payment_agreements')->where('user_id', $user->getKey())->update(['status' => 'closed']);
        DB::table('commercial_payment_attempts')->where('user_id', $user->getKey())->update(['next_attempt_at' => null]);
        DB::table('commercial_credit_purchases')->where('user_id', $user->getKey())->orderBy('id')->chunkById(100, function ($rows): void {
            foreach ($rows as $row) {
                ReconcileCommercialFinance::dispatch('purchase', $row->id);
            }
        });
        $this->accounts->event($user, 'account.dispute_closed', ['reason' => 'Customer won a payment dispute']);
        $this->notice($user, 'Account permanently closed', 'The dispute was resolved in your favour. Your account is permanently closed. Your payment provider handles the disputed amount. Other purchases are not automatically refunded. Orders may remain open on your exchanges and may execute. Trademinator no longer controls them; you remain responsible for these orders.');
    }

    private function notice(User $user, string $title, string $message): void
    {
        DB::afterCommit(function () use ($user, $title, $message): void {
            try {
                $user->notify((new CommercialNotice($title, $message))->onQueue('commercial'));
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
