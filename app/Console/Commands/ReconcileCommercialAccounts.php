<?php

namespace App\Console\Commands;

use App\Domain\Commercial\CommercialGrants;
use App\Domain\Commercial\MarketSlots;
use App\Domain\Commercial\SubscriptionLifecycle;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ReconcileCommercialAccounts extends Command
{
    protected $signature = 'trademinator:commercial-reconcile';

    protected $description = 'Reconcile commercial expirations, complimentary grants and market reservations';

    public function handle(SubscriptionLifecycle $lifecycle, CommercialGrants $grants, MarketSlots $slots): int
    {
        $due = DB::table('commercial_accounts')->select('user_id')
            ->where('ends_at', '<=', now())->orWhereNotNull('fallback_market_id')
            ->union(DB::table('commercial_reservations')->select('user_id'))
            ->union(DB::table('commercial_grants')->select('user_id')->whereNull('finished_at')
                ->whereNull('revoked_at')->where('starts_at', '<=', now())
                ->where(function (Builder $q): void {
                    $q->whereNull('activated_at')->orWhere('ends_at', '<=', now())
                        ->orWhere(fn (Builder $q) => $q->whereNull('week_notice_at')->where('ends_at', '<=', now()->addDays(7)))
                        ->orWhere(fn (Builder $q) => $q->whereNull('day_notice_at')->where('ends_at', '<=', now()->addDay()));
                }))
            ->union(DB::table('market_subscriptions as s')->select('s.user_id')->join('market_feeds as f', 's.market_id', '=', 'f.market_id')
                ->where('s.active', true)->where('f.status', 'delisted'));
        $processed = $failed = 0;
        foreach (User::query()->whereIn('user_id', $due)->lazyById(100, 'user_id') as $user) {
            try {
                $lifecycle->expire($user);
                $grants->reconcile($user);
                $slots->reconcile($user);
                $processed++;
            } catch (Throwable $error) {
                report($error);
                $failed++;
            }
        }

        $this->info("Reconciled {$processed} accounts. Failed {$failed}.");

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
