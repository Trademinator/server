<?php

namespace App\Console\Commands;

use App\Domain\Commercial\CommercialHealth;
use App\Domain\Commercial\CreditWarnings;
use App\Domain\Commercial\MarketHours;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

final class RenewCommercialMarketHours extends Command
{
    protected $signature = 'trademinator:commercial-renew-hours';

    protected $description = 'Renew due market hours for active Client instances without charging missed hours';

    public function handle(MarketHours $hours, CreditWarnings $warnings): int
    {
        $due = DB::table('commercial_market_access')->select('user_id')->where('state', 'active')
            ->where(fn (Builder $query): Builder => $query->whereNull('paid_until')->orWhere('paid_until', '<=', now('UTC')));
        $charged = $failed = 0;
        foreach (User::query()->whereIn('user_id', $due)->whereNull('suspended_at')->whereNotNull('email_verified_at')->lazyById(100, 'user_id') as $user) {
            try {
                $charged += $hours->scheduledRenew($user);
            } catch (Throwable $error) {
                report($error);
                $failed++;
            }
        }
        // Crossings can happen between charges, including the final already-paid hour.
        $active = DB::table('commercial_market_access as a')->join('commercial_client_instances as i', function ($join) {
            $join->on('a.user_id', '=', 'i.user_id')->on('a.instance_id', '=', 'i.instance_id');
        })->where('a.state', 'active')->whereNull('i.stopped_at')
            ->where('i.last_seen_at', '>', now('UTC')->subSeconds(config('commercial.offline_grace_seconds')))->select('a.user_id');
        foreach (User::query()->whereIn('user_id', $active)->whereNull('suspended_at')->whereNull('commercial_closed_at')->whereNotNull('email_verified_at')->lazyById(100, 'user_id') as $user) {
            try {
                $warnings->check($user);
            } catch (Throwable $error) {
                report($error);
                $failed++;
            }
        }
        $this->info("Purchased {$charged} market hours. Failed {$failed} accounts.");

        if (! $failed) {
            CommercialHealth::beat('renewals');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
