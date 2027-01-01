<?php

namespace App\Domain\Intelligence;

use App\Domain\MarketData\CandleTimeframe;
use App\Models\Market;
use App\Models\MarketSignal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Shared first-publication delays. No subscriber identities or model lifetimes. */
final class SignalPublicationTiming
{
    private const WINDOW_MS = 120 * 86_400_000;

    private const MINIMUM = 100;

    public function __construct(private readonly CandleTimeframe $timeframe) {}

    /** Compute once before publication. An observation cannot influence its own deadline. */
    public function policy(Market $market, string $period, int $close): array
    {
        $next = $this->timeframe->next($close, $period);
        $limit = $this->timeframe->next($next, $period);
        $samples = DB::table('signal_publication_samples')
            ->where('period', $this->periodKey($period))
            ->where('decision_at_ms', '>=', now()->getTimestampMs() - self::WINDOW_MS)
            ->where('decision_at_ms', '<', $close);

        $pools = [
            'market' => (clone $samples)->where('market_id', $market->getKey()),
            'exchange' => (clone $samples)->whereIn('market_id', DB::table('markets')
                ->select('market_id')->where('exchange_id', $market->exchange_id)),
            'global' => $samples,
        ];
        foreach ($pools as $scope => $pool) {
            $count = $pool->count();
            if ($count < self::MINIMUM) {
                continue;
            }
            // Nearest rank ceil(0.99 * n), counted from the high end.
            $p99 = $this->percentile($pool, $count);
            if ($p99 === null) {
                continue;
            }
            $grace = min($limit - $next, max(1, intdiv(11 * $p99 + 9999, 10000)) * 1000);

            return ['basis' => $scope, 'observations' => $count, 'p99_ms' => $p99,
                'allowance_ms' => $grace, 'expires_at_ms' => $next + $grace];
        }

        return ['basis' => 'two_candles', 'observations' => $count, 'p99_ms' => null,
            'allowance_ms' => $limit - $next, 'expires_at_ms' => $limit];
    }

    private function percentile(Builder $pool, int $count): ?int
    {
        $delay = $pool->orderByDesc('delay_ms')->offset(intdiv($count, 100))->value('delay_ms');

        return $delay === null ? null : (int) $delay;
    }

    /** Replays, initial history and repairs remain visible in the journal only. */
    public function origin(Market $market, string $period, int $close, bool $live): string
    {
        if (! $live) {
            return 'replay';
        }
        if ($close > now()->getTimestampMs()) {
            return 'future';
        }
        if (! $market->subscriptions()->where('active', true)
            ->where('created_at', '<=', Carbon::createFromTimestampMsUTC($close))->exists()) {
            return 'initial_history';
        }
        $open = $this->timeframe->previous($close, $period);
        $historical = DB::table('market_history_changes as c')
            ->join('market_history_backfills as b', 'b.history_id', '=', 'c.history_id')
            ->where('b.market_id', $market->getKey())->where('b.period', $period)
            ->where('c.from_ms', '<=', $open)->where('c.to_ms', '>=', $open)->exists();

        return $historical ? 'history_change' : 'live';
    }

    public function observe(MarketSignal $signal): void
    {
        $close = $signal->decision_at_ms;
        if (! $signal->wasRecentlyCreated || ($signal->payload['publication_origin'] ?? null) !== 'live'
            || $close === null || $close > $signal->recorded_at_ms
            || $close < $signal->recorded_at_ms - self::WINDOW_MS) {
            return;
        }

        // Preserve real delays even during outages. Only the allowance is capped.
        DB::table('signal_publication_samples')->insertOrIgnore([
            'market_id' => $signal->market_id, 'period' => $this->periodKey($signal->period),
            'decision_at_ms' => $close, 'delay_ms' => $signal->recorded_at_ms - $close,
        ]);
    }

    public function prune(): void
    {
        DB::table('signal_publication_samples')->where('decision_at_ms', '<', now()->getTimestampMs() - self::WINDOW_MS)
            ->limit(5000)->delete();
    }

    private function periodKey(string $period): string
    {
        // Distinguish 1M from 1m even on case-insensitive database collations.
        return str_replace('M', 'mo', $period);
    }
}
