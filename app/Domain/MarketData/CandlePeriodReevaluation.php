<?php

namespace App\Domain\MarketData;

use App\Domain\Commercial\MarketDemand;
use App\Models\MarketFeed;
use App\Repositories\ExchangeRepository;
use App\Repositories\TickerRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

use function Trademinator\Time\periods_to_seconds;

final class CandlePeriodReevaluation
{
    // Audit metadata only. The deployed code always runs the current algorithm.
    public const int VERSION = 7;

    public function __construct(
        private readonly ExchangeRepository $exchanges,
        private readonly TickerRepository $tickers,
        private readonly CandleQuality $quality,
        private readonly CandlePeriodViability $viability,
        private readonly MarketHistoryBackfill $history,
        private readonly HistoryDepth $depth,
        private readonly CandlePeriodRuns $runs,
    ) {}

    /** @return array<string, mixed> */
    public function evaluate(MarketFeed $feed, bool $dryRun = false, bool $force = false): array
    {
        $feed->loadMissing('market.exchange');
        $market = $feed->market;
        $exchange = $market->exchange;

        $demand = MarketDemand::source($market);
        if ($demand === null) {
            return $this->result($feed, 'inactive', 'Market has no active subscriptions.');
        }
        if (! $force && ! $dryRun && $feed->selection_next_attempt_at?->isFuture()) {
            return $this->result($feed, 'deferred', 'The next automatic candle-period evaluation is not due yet.');
        }

        $lock = Cache::lock('trademinator:candle-period-evaluation:'.$feed->market_id, 300);
        if (! $lock->get()) {
            return $this->result($feed, 'busy', 'Another candle-period evaluation is already running.');
        }

        try {
            if (! $dryRun) {
                MarketDemand::started($demand);
            }
            $this->exchanges->setExchange($exchange, symbol: $market->symbol);
            $configured = array_values(array_filter((array) config('candle_period.periods', CandleTimeframe::SUPPORTED), 'is_string'));
            $supported = array_values(array_intersect($configured, array_keys($this->exchanges->periods()), CandleTimeframe::SUPPORTED));
            usort($supported, fn (string $a, string $b): int => periods_to_seconds($a) <=> periods_to_seconds($b));
            if ($supported === []) {
                return $this->defer($feed, $dryRun, 'no_supported_period', 'The exchange has no Trademinator-supported candle periods.');
            }

            $metadata = $this->exchanges->candleMarketMetadata($market->symbol);
            $takerFee = MarketCatalog::takerFee($metadata['taker'] ?? null, $exchange->class);
            if ($takerFee === null) {
                return $this->defer($feed, $dryRun, 'fee_unavailable', 'A published one-side taker fee is required for economic candle-period evaluation.');
            }

            $primaryDays = max(1, (int) config('candle_period.evaluation_days', 60));
            $fallbackDays = max(0, (int) config('candle_period.fallback_days', 30));
            $maximumTrueFlatRatio = max(0.0, min(1.0, (float) config('candle_period.max_true_flat_ratio', 0.10)));
            $shorterFlatRatio = min($maximumTrueFlatRatio,
                max(0.0, (float) config('candle_period.shorter_reentry_flat_ratio', 0.05)));
            $confirmationWindows = max(1, min(4, (int) config('candle_period.shorter_confirmation_windows', 2)));
            $nowMs = now()->getTimestampMs();
            $cutoff = $feed->selection_evaluation_cutoff_ms;
            $maximumAgeMs = max(1, (int) config('candle_period.reevaluation_hours', 24)) * 3_600_000;
            // Keep the comparison and all its confirmation windows fixed across retries.
            // An abandoned cycle must not eventually publish a stale decision.
            $toMs = $cutoff !== null && $cutoff <= $nowMs && $cutoff > $nowMs - $maximumAgeMs
                ? $cutoff : $nowMs;
            $attempts = $flatFailures = $depthResults = [];

            // Fallback is a separate comparison round: never rank 60-day and 90-day scores together.
            foreach (array_unique([$primaryDays, $primaryDays + $fallbackDays]) as $days) {
                $candidates = [];
                $pending = false;
                foreach ($supported as $period) {
                    if (isset($flatFailures[$period])) {
                        continue;
                    }
                    $isShorter = $feed->selected_period !== null
                        && in_array($feed->selected_period, CandleTimeframe::SUPPORTED, true)
                        && periods_to_seconds($period) < periods_to_seconds($feed->selected_period);
                    $flatLimit = $isShorter ? $shorterFlatRatio : $maximumTrueFlatRatio;
                    $candidate = null;
                    $confirmed = true;
                    for ($window = 1; $window <= ($isShorter ? $confirmationWindows : 1); $window++) {
                        $evaluation = $this->evaluateWindow($feed, $period, $days,
                            $toMs - ($window - 1) * $days * 86_400_000, $flatLimit,
                            $takerFee, $dryRun, $isShorter ? $window : null);
                        $attempts[] = $evaluation['attempt'];
                        $status = $evaluation['attempt']['status'];
                        if ($status !== 'passed') {
                            $pending = $pending || in_array($status, ['needs_backfill', 'needs_refresh'], true);
                            if ($status === 'flat_failed') {
                                // A longer aggregate must not conceal a failed recent/confirmation flat cap.
                                $flatFailures[$period] = true;
                            }
                            $confirmed = false;
                            break;
                        }
                        if ($window === 1) {
                            $candidate = $evaluation['candidate'];
                        }
                    }
                    if (! $confirmed) {
                        continue;
                    }
                    if (! array_key_exists($period, $depthResults)) {
                        $probe = $this->depth->depthProbe($period, $toMs);
                        $depthResults[$period] = $this->exchanges->hasHistoricalData($market->symbol, $period,
                            $probe['from'], $probe['until'], $probe['limit']);
                    }
                    if (! $depthResults[$period]) {
                        $attempts[array_key_last($attempts)]['status'] = 'depth_failed';

                        continue;
                    }
                    $candidate['quality'] += ['max_true_flat_ratio' => $flatLimit,
                        'shorter_reentry' => $isShorter,
                        'confirmation_windows' => $isShorter ? $confirmationWindows : 1,
                        'confirmation_window_days' => $days];
                    $candidates[] = $candidate;
                }

                if ($pending) {
                    if (! $dryRun) {
                        $this->scheduleRetry($feed, (int) config('candle_period.backfill_retry_minutes', 15), $toMs, $attempts);
                    }

                    return $this->result($feed, $dryRun ? 'needs_backfill' : 'pending',
                        "Candidate comparison needs history for the {$days}-day evaluation or confirmation windows; existing selection retained.",
                        $attempts);
                }
                if ($candidates !== []) {
                    usort($candidates, static fn (array $a, array $b): int => ($b['runs']['p50'] <=> $a['runs']['p50'])
                        ?: ($b['runs']['p95'] <=> $a['runs']['p95'])
                        ?: (($b['economic']['swings']['fee_margin_p25'] ?? $b['economic']['swings']['p25'])
                            <=> ($a['economic']['swings']['fee_margin_p25'] ?? $a['economic']['swings']['p25']))
                        ?: (($b['economic']['swings']['fee_margin_p50'] ?? $b['economic']['swings']['p50'])
                            <=> ($a['economic']['swings']['fee_margin_p50'] ?? $a['economic']['swings']['p50']))
                        ?: ($a['economic']['rejected_reversal_ratio'] <=> $b['economic']['rejected_reversal_ratio'])
                        ?: (periods_to_seconds($a['period']) <=> periods_to_seconds($b['period'])));
                    $winner = $candidates[0];

                    return $this->accept($feed, $winner['period'], $days,
                        $winner['sample_from_ms'], $winner['sample_to_ms'],
                        [...$winner['quality'], 'runs' => $winner['runs']], $winner['economic'],
                        (float) config('candle_period.quality_threshold', 0.7),
                        (float) config('candle_period.minimum_coverage', 0.8), $dryRun, $attempts);
                }
            }

            if (! $dryRun) {
                $this->scheduleRetry($feed, (int) config('candle_period.no_candidate_retry_minutes', 360), null, $attempts);
            }

            return $this->result($feed, 'no_candidate',
                'No supported period passed quality, flatness, history depth, BUY/SELL density with available run, reversal and finalized-swing statistics.',
                $attempts);
        } finally {
            $lock->release();
        }
    }

    /** @return array{attempt: array<string, mixed>, candidate?: array<string, mixed>} */
    private function evaluateWindow(MarketFeed $feed, string $period, int $days, int $toMs,
        float $flatLimit, float $takerFee, bool $dryRun, ?int $confirmationWindow): array
    {
        $fromMs = max(0, $toMs - $days * 86_400_000);
        $attempt = ['period' => $period, 'days' => $days, 'flat_limit' => $flatLimit,
            'confirmation_window' => $confirmationWindow];
        $candles = $this->window($feed->market->exchange->class, $feed->market->symbol, $period, $fromMs, $toMs);
        $recentDays = min($days, max(1, (int) config('candle_period.recent_flat_days', 7)));
        $flatness = $this->flatness($candles, $period, $fromMs, $toMs, $recentDays);
        $attempt += $flatness;

        // Treat every possible missing candle as non-flat. If even that best case
        // exceeds the cap, neither a backfill nor a tail refresh can rescue it.
        if ($flatness['flat_lower_bound'] > $flatLimit || $flatness['recent_flat_lower_bound'] > $flatLimit) {
            return ['attempt' => [...$attempt, 'status' => 'flat_failed',
                'flat_failure_window' => $flatness['flat_lower_bound'] > $flatLimit ? 'evaluation' : 'recent',
                'flat_evidence' => 'lower_bound']];
        }

        $historyState = $this->historyState($feed, $period, $fromMs, $candles);
        if ($historyState === 'pending') {
            if (! $dryRun) {
                $this->history->dispatchCandidate($feed, $period, $fromMs);
            }

            return ['attempt' => [...$attempt, 'status' => 'needs_backfill']];
        }
        if ($historyState === 'unavailable') {
            return ['attempt' => [...$attempt, 'status' => 'history_unavailable']];
        }
        if (! $this->coversWindowEnd($candles, $period, $toMs)) {
            if (! $dryRun) {
                $latestMs = $candles === [] ? $fromMs : (int) $candles[array_key_last($candles)]['microtimestamp'];
                $this->history->refreshCandidate($feed, $period, max($fromMs, $latestMs), $toMs);
            }

            return ['attempt' => [...$attempt, 'status' => 'needs_refresh']];
        }

        if ($flatness['recent_true_flat_ratio'] !== null && $flatness['recent_true_flat_ratio'] > $flatLimit) {
            return ['attempt' => [...$attempt, 'status' => 'flat_failed',
                'flat_failure_window' => 'recent', 'flat_evidence' => 'observed']];
        }
        if ($flatness['recent_coverage_ratio'] < (float) config('candle_period.minimum_coverage', 0.8)) {
            return ['attempt' => [...$attempt, 'status' => 'coverage_failed']];
        }

        $diagnostics = [];
        $quality = $this->quality->choose([$period => $candles], (float) $feed->market->tick_size,
            (float) config('candle_period.quality_threshold', 0.7), 0,
            (float) config('candle_period.minimum_coverage', 0.8), $flatLimit, $diagnostics);
        $attempt['true_flat_ratio'] = $diagnostics[$period]['true_flat_ratio'] ?? null;
        if ($quality === null) {
            $status = $diagnostics[$period]['status'] ?? 'quality_failed';

            return ['attempt' => [...$attempt, 'status' => $status,
                ...($status === 'flat_failed' ? ['flat_failure_window' => 'evaluation', 'flat_evidence' => 'observed'] : [])]];
        }

        $quality['quality'] += [
            'recent_window_days' => $recentDays,
            'recent_true_flat_ratio' => $flatness['recent_true_flat_ratio'],
            'recent_coverage_ratio' => $flatness['recent_coverage_ratio'],
        ];
        $runs = $this->runs->evaluate($candles, $period);
        $economic = $this->viability->evaluate($candles, $takerFee,
            (float) config('candle_period.minimum_action_ratio', 0.02), $period);
        $status = match (true) {
            $economic['rejected_reversal_ratio'] === null => 'insufficient_reversal_evidence',
            $economic['swings']['count'] === 0 => 'insufficient_swing_evidence',
            ! $economic['passes'] => 'economic_failed',
            $runs['count'] === 0 => 'insufficient_run_evidence',
            default => 'passed',
        };
        $attempt += ['status' => $status, 'run_p50' => $runs['p50'], 'run_p95' => $runs['p95'],
            'run_count' => $runs['count'], ...$economic];

        return ['attempt' => $attempt, 'candidate' => [
            'period' => $period, 'runs' => $runs, 'economic' => $economic, 'quality' => $quality['quality'],
            'sample_from_ms' => (int) $candles[0]['microtimestamp'],
            'sample_to_ms' => (int) $candles[array_key_last($candles)]['microtimestamp'],
        ]];
    }

    /**
     * Count flat candles without requiring complete history. A fixed-duration
     * window can contain at most floor(duration / period) fully closed candles.
     * The repository yields unique chronological candle timestamps.
     *
     * @param  list<array<string, mixed>>  $candles
     * @return array<string, mixed>
     */
    private function flatness(array $candles, string $period, int $fromMs, int $toMs, int $recentDays): array
    {
        $step = periods_to_seconds($period) * 1000;
        $recentFrom = max($fromMs, $toMs - $recentDays * 86_400_000);
        $count = count($candles);
        $expected = max(1, $count, intdiv($toMs - $fromMs, $step));
        $flats = $recentCount = $recentFlats = 0;
        foreach ($candles as $candle) {
            $flat = CandleQuality::isTrueFlat($candle);
            $flats += (int) $flat;
            if ((int) $candle['microtimestamp'] >= $recentFrom) {
                $recentCount++;
                $recentFlats += (int) $flat;
            }
        }
        $recentExpected = max(1, $recentCount, intdiv($toMs - $recentFrom, $step));

        return [
            'true_flat_ratio' => $count === 0 ? null : $flats / $count,
            'flat_lower_bound' => $flats / $expected,
            'recent_window_days' => $recentDays,
            'recent_true_flat_ratio' => $recentCount === 0 ? null : $recentFlats / $recentCount,
            'recent_flat_lower_bound' => $recentFlats / $recentExpected,
            'recent_coverage_ratio' => $recentCount / $recentExpected,
        ];
    }

    /** @param list<array<string, mixed>> $candles */
    private function coversWindowEnd(array $candles, string $period, int $untilMs): bool
    {
        if ($candles === []) {
            return false;
        }
        // Allow the last completed candle to be up to one timeframe behind the
        // window cutoff. Do not treat a small burst at the beginning as a full week.
        $timeframe = new CandleTimeframe;
        $lastMs = (int) $candles[array_key_last($candles)]['microtimestamp'];

        return $timeframe->next($timeframe->next($lastMs, $period), $period) >= $untilMs;
    }

    /** @return list<array<string, mixed>> */
    private function window(string $exchange, string $symbol, string $period, int $fromMs, int $toMs): array
    {
        $timeframe = new CandleTimeframe;
        $candles = [];
        foreach ($this->tickers->streamHistory($exchange, $symbol, $period, $fromMs, $toMs) as $candle) {
            if ($timeframe->next((int) $candle['microtimestamp'], $period) <= $toMs) {
                $candles[] = [
                    'microtimestamp' => (int) $candle['microtimestamp'],
                    'open' => $candle['open'] ?? null,
                    'high' => $candle['high'] ?? null,
                    'low' => $candle['low'] ?? null,
                    'close' => $candle['close'] ?? null,
                    'volume' => $candle['volume'] ?? null,
                ];
            }
        }

        return $candles;
    }

    /** @param list<array<string, mixed>> $candles */
    private function historyState(MarketFeed $feed, string $period, int $fromMs, array $candles): string
    {
        $timeframe = new CandleTimeframe;
        if ($candles !== [] && (int) $candles[0]['microtimestamp'] <= $timeframe->next($fromMs, $period)) {
            return 'ready';
        }

        $state = DB::table('market_history_backfills')->where('market_id', $feed->market_id)
            ->where('period', $period)->first();
        if ($state === null) {
            return 'pending';
        }
        if ($state->before_ms !== null && (int) $state->before_ms <= $fromMs) {
            return 'ready';
        }
        if ($state->status === 'paused') {
            return 'unavailable';
        }
        if ($state->status === 'complete' && $state->reason !== 'target_reached') {
            return 'unavailable';
        }

        return 'pending';
    }

    private function accept(MarketFeed $feed, string $period, int $days,
        int $sampleFromMs, int $sampleToMs,
        array $quality, array $economic, float $threshold, float $coverage, bool $dryRun, array $attempts): array
    {
        $current = $feed->selected_period;
        if ($dryRun) {
            return $this->result($feed, $current === $period ? 'unchanged' : 'would_switch',
                $current === $period ? "{$period} remains the selected period." : "Would switch {$current} to {$period}.",
                $attempts, $period, $days, $economic);
        }

        DB::transaction(function () use ($feed, $period, $sampleFromMs, $sampleToMs, $quality, $economic, $threshold, $coverage): void {
            $locked = MarketFeed::query()->whereKey($feed->market_id)->lockForUpdate()->firstOrFail();
            $locked->forceFill([
                'selected_period' => $period,
                'selection_version' => self::VERSION,
                'selection_evaluation_cutoff_ms' => null,
                'selection_health' => 'healthy',
                'selection_health_reason' => null,
                'selection_checked_at' => now(),
                'selection_next_attempt_at' => null,
                'next_pull_at' => now(),
            ])->save();

            DB::table('candle_period_selections')->insert([
                'selection_id' => (string) Str::uuid7(),
                'exchange' => $feed->market->exchange->class,
                'symbol' => $feed->market->symbol,
                'period' => $period,
                'sample_from_ms' => $sampleFromMs,
                'sample_to_ms' => $sampleToMs,
                'threshold' => $threshold,
                'minimum_coverage' => $coverage,
                'quality' => json_encode([...$quality, 'economic' => $economic, 'selection_version' => self::VERSION], JSON_THROW_ON_ERROR),
                'created_at' => now(),
            ]);

            DB::table('market_history_backfills')->where('market_id', $feed->market_id)->where('period', $period)
                ->whereNotNull('target_start_ms')->update([
                    'target_start_ms' => null,
                    'status' => 'active',
                    'reason' => null,
                    'failures' => 0,
                    'last_error' => null,
                    'next_attempt_at' => now(),
                    'updated_at' => now(),
                ]);
        });

        $feed->refresh();

        $result = $this->result($feed, $current === $period ? 'unchanged' : 'switched',
            $current === $period ? "{$period} remains the selected period." : "Selected period changed from {$current} to {$period}.",
            $attempts, $period, $days, $economic);
        $result['current_period'] = $current;

        return $result;
    }

    private function defer(MarketFeed $feed, bool $dryRun, string $status, string $reason): array
    {
        if (! $dryRun) {
            $this->scheduleRetry($feed, (int) config('candle_period.no_candidate_retry_minutes', 360));
        }

        return $this->result($feed, $status, $reason);
    }

    private function scheduleRetry(MarketFeed $feed, int $minutes, ?int $cutoffMs = null, array $attempts = []): void
    {
        MarketFeed::query()->whereKey($feed->market_id)->where('selected_period', $feed->selected_period)->update([
            'selection_checked_at' => now(),
            'selection_next_attempt_at' => now()->addMinutes(max(1, $minutes)),
            'selection_evaluation_cutoff_ms' => $cutoffMs,
            ...$this->selectionHealth($feed, $attempts),
        ]);
        $feed->refresh();
    }

    /**
     * Health is separate from collection state: keep collecting the existing
     * period, but never describe a rejected selection as a healthy one.
     *
     * @return array{selection_health: string, selection_health_reason: ?string}
     */
    private function selectionHealth(MarketFeed $feed, array $attempts): array
    {
        $health = $feed->selection_health ?? 'unverified';
        $reason = $feed->selection_health_reason;
        if ($feed->selected_period === null) {
            return ['selection_health' => 'unverified', 'selection_health_reason' => null];
        }
        foreach (array_reverse($attempts) as $attempt) {
            if ($attempt['period'] !== $feed->selected_period) {
                continue;
            }
            $status = $attempt['status'];
            if ($status === 'passed') {
                return ['selection_health' => 'healthy', 'selection_health_reason' => null];
            }
            if (! in_array($status, ['needs_backfill', 'needs_refresh'], true)) {
                return ['selection_health' => 'degraded', 'selection_health_reason' => $status];
            }
            // Older definitive failures in this same cycle still apply.
        }

        return ['selection_health' => $health === 'degraded' ? $health : 'unverified',
            'selection_health_reason' => $health === 'degraded' ? $reason : null];
    }

    /** @param list<array<string, mixed>> $attempts
     * @return array<string, mixed>|null
     */
    private function latestEconomicAttempt(array $attempts): ?array
    {
        for ($index = count($attempts) - 1; $index >= 0; $index--) {
            $attempt = $attempts[$index];
            if (! array_key_exists('buy_ratio', $attempt) || ! array_key_exists('sell_ratio', $attempt)) {
                continue;
            }

            return $attempt;
        }

        return null;
    }

    /** @return array<string, mixed> */
    private function result(MarketFeed $feed, string $status, string $reason, array $attempts = [],
        ?string $period = null, ?int $days = null, ?array $economic = null): array
    {
        $lastEconomic = $economic ?? $this->latestEconomicAttempt($attempts);
        $selectedAttempt = null;
        foreach ($attempts as $attempt) {
            if ($period !== null && $attempt['period'] === $period
                && ($days === null || $attempt['days'] === $days)
                && ($attempt['confirmation_window'] ?? 1) === 1) {
                $selectedAttempt = $attempt;
            }
        }

        return [
            'market_id' => $feed->market_id,
            'exchange' => $feed->market->exchange->class,
            'symbol' => $feed->market->symbol,
            'current_period' => $feed->selected_period,
            ...($attempts === [] ? ['selection_health' => $feed->selection_health ?? 'unverified',
                'selection_health_reason' => $feed->selection_health_reason] : $this->selectionHealth($feed, $attempts)),
            // Result means a candidate that actually passed. Keep it null while
            // evaluation is pending, blocked or waiting for candidate history.
            'selected_period' => $period,
            'status' => $status,
            'reason' => $reason,
            'window_days' => $days ?? ($lastEconomic['days'] ?? null),
            'buy_ratio' => $lastEconomic['buy_ratio'] ?? null,
            'sell_ratio' => $lastEconomic['sell_ratio'] ?? null,
            'true_flat_ratio' => $selectedAttempt['true_flat_ratio'] ?? null,
            'run_p50' => $selectedAttempt['run_p50'] ?? null,
            'run_p95' => $selectedAttempt['run_p95'] ?? null,
            'run_count' => $selectedAttempt['run_count'] ?? null,
            'rejected_reversal_ratio' => $selectedAttempt['rejected_reversal_ratio'] ?? null,
            'reversals_tested' => $selectedAttempt['reversals_tested'] ?? null,
            'swings' => $selectedAttempt['swings'] ?? null,
            'attempts' => $attempts,
        ];
    }
}
