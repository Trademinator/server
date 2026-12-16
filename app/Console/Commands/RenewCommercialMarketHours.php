<?php

namespace App\Console\Commands;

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

    public function handle(MarketHours $hours): int
    {
        $due = DB::table('commercial_market_access')->select('user_id')->where('state', 'active')
            ->where(fn (Builder $query): Builder => $query->whereNull('paid_until')->orWhere('paid_until', '<=', now('UTC')));
        $charged = $failed = 0;
        foreach (User::query()->whereIn('user_id', $due)->whereNull('suspended_at')->whereNotNull('email_verified_at')->lazyById(100, 'user_id') as $user) {
            try {
                $charged += $hours->renew($user);
            } catch (Throwable $error) {
                report($error);
                $failed++;
            }
        }
        $this->info("Purchased {$charged} market hours. Failed {$failed} accounts.");

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
