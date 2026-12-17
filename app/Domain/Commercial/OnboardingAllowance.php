<?php

namespace App\Domain\Commercial;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class OnboardingAllowance
{
    /**
     * Calculate both boundaries from the original anniversary so that February
     * never changes a January 31 subscriber's March reset to March 28.
     *
     * @return array{string, string}
     */
    private function period(object $account, array $access): array
    {
        $origin = $account->type === 'free' && isset($access['grant_start'])
            ? $access['grant_start'] : $account->allowance_anchor;
        $anchor = CarbonImmutable::parse($origin, 'UTC')->utc();
        $now = now('UTC');
        $months = ($now->year - $anchor->year) * 12 + $now->month - $anchor->month;
        if ($anchor->addMonthsNoOverflow($months)->isAfter($now)) {
            $months--;
        }

        return [
            $anchor->addMonthsNoOverflow($months)->toDateTimeString(),
            $anchor->addMonthsNoOverflow($months + 1)->toDateTimeString(),
        ];
    }

    /** @return array{used:int,remaining:?int,reset_at:string,adjustment:int} */
    public function summary(User $user, object $account, array $access): array
    {
        [$start, $reset] = $this->period($account, $access);

        return $this->usage($user, $access, $start, $reset);
    }

    /** @return array{used:int,remaining:?int,reset_at:string,adjustment:int} */
    private function usage(User $user, array $access, string $start, string $reset): array
    {
        $totals = DB::table('commercial_onboarding')
            ->where('user_id', $user->user_id)->where('period_start', $start)
            ->selectRaw("COUNT(CASE WHEN state IN ('reserved','started','completed','cancelled') THEN 1 END) AS consumed")
            ->selectRaw('SUM(adjustment) AS adjustment')->first();

        $limit = $access['unrestricted'] ? null : $access['onboarding'];
        $used = (int) $totals->consumed;
        $adjustment = (int) $totals->adjustment;

        return [
            'used' => $used,
            'remaining' => $limit === null ? null : max(0, $limit + $adjustment - $used),
            'reset_at' => $reset,
            'adjustment' => $adjustment,
        ];
    }

    /**
     * Called under the account and target market locks, before publishing a
     * new reservation. One charge belongs to the shared work until it closes.
     */
    public function reserve(User $user, object $account, array $access, string $marketId): void
    {
        if ($access['unrestricted'] || $access['slug'] === 'credits') {
            return;
        }
        if ($access['slug'] === 'free' && ! isset($access['grant_id'])) {
            throw new InvalidArgumentException('Free accounts may select only ready markets.');
        }

        if (DB::table('commercial_onboarding')->where('pending_market_id', $marketId)
            ->lockForUpdate()->first(['id']) || $this->hasDemand($marketId)) {
            return;
        }

        [$start, $reset] = $this->period($account, $access);
        if ($this->usage($user, $access, $start, $reset)['remaining'] === 0) {
            throw new InvalidArgumentException("The monthly market onboarding allowance is exhausted until {$reset} UTC.");
        }

        DB::table('commercial_onboarding')->insert([
            'id' => (string) Str::uuid7(), 'user_id' => $user->user_id,
            'period_start' => $start, 'market_id' => $marketId,
            'pending_market_id' => $marketId, 'state' => 'reserved', 'created_at' => now('UTC'),
        ]);
    }

    private function hasDemand(string $marketId): bool
    {
        return DB::table('market_subscriptions as s')->join('users as u', 'u.user_id', '=', 's.user_id')
            ->where('s.market_id', $marketId)->where('s.active', true)->whereNull('u.suspended_at')->exists()
            || DB::table('commercial_reservations as r')->join('users as u', 'u.user_id', '=', 'r.user_id')
                ->where('r.target_market_id', $marketId)->whereNull('u.suspended_at')->exists();
    }

    public function started(string $marketId): void
    {
        DB::table('commercial_onboarding')->where('pending_market_id', $marketId)
            ->where('state', 'reserved')->update(['state' => 'started', 'started_at' => now('UTC')]);
    }

    public function completed(string $marketId): void
    {
        DB::table('commercial_onboarding')->where('pending_market_id', $marketId)
            ->update(['state' => 'completed', 'pending_market_id' => null, 'closed_at' => now('UTC')]);
    }

    /**
     * Cancellation is refundable only before work begins and only after the last
     * interested account leaves. A definitive failure refunds the original period.
     */
    public function release(string $marketId, bool $failed): void
    {
        DB::transaction(function () use ($marketId, $failed): void {
            $row = DB::table('commercial_onboarding')->where('pending_market_id', $marketId)
                ->lockForUpdate()->first(['id', 'started_at']);
            if (! $row || (! $failed && $this->hasDemand($marketId))) {
                return;
            }

            $state = $failed ? 'refunded' : ($row->started_at === null ? 'released' : 'cancelled');
            DB::table('commercial_onboarding')->where('id', $row->id)
                ->update(['state' => $state, 'pending_market_id' => null, 'closed_at' => now('UTC')]);
        });
    }

    public function adjust(User $user, int $amount, string $reason, string $actorId): void
    {
        $reason = trim($reason);
        if (! User::query()->find($actorId)?->can('manage-server')) {
            throw new InvalidArgumentException('Only a server owner can adjust the onboarding allowance.');
        }
        if ($amount === 0 || abs($amount) > 1000000 || $reason === '' || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Provide a non-zero adjustment of up to 1,000,000 and a reason of up to 500 characters.');
        }

        $accounts = app(CommercialAccounts::class);
        $accounts->locked($user, function (object $account) use ($accounts, $user, $amount, $reason, $actorId): void {
            [$start] = $this->period($account, $accounts->access($user, $account));
            $now = now('UTC');
            DB::table('commercial_onboarding')->insert([
                'id' => (string) Str::uuid7(), 'user_id' => $user->user_id,
                'period_start' => $start, 'state' => 'adjusted', 'adjustment' => $amount,
                'actor_id' => $actorId, 'reason' => $reason, 'created_at' => $now, 'closed_at' => $now,
            ]);
            $accounts->event($user, 'onboarding.adjusted', ['amount' => $amount, 'reason' => $reason, 'period_start' => $start], $actorId);
        });
    }
}
