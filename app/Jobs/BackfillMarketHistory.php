<?php

namespace App\Jobs;

use App\Domain\Commercial\MarketDemand;
use App\Domain\Intelligence\BackfillIntelligence;
use App\Domain\MarketData\CandleTimeframe;
use App\Domain\MarketData\ExchangeMetadata;
use App\Domain\MarketData\HistoryChanges;
use App\Domain\MarketData\HistoryDepth;
use App\Domain\MarketData\MarketHistoryBackfill;
use App\Models\MarketFeed;
use App\Models\Ticker;
use App\Repositories\ExchangeRepository;
use App\Repositories\TickerRepository;
use ccxt\NotSupported;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;
use Throwable;

final class BackfillMarketHistory implements ShouldQueue
{
    use Queueable;

    public int $tries = 20;

    public int $maxExceptions = 1;

    public int $timeout = 120;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $historyId, public readonly string $leaseToken) {}

    public function handle(MarketHistoryBackfill $history, ExchangeRepository $exchanges,
        TickerRepository $tickers, ExchangeMetadata $metadata, BackfillIntelligence $intelligence): void
    {
        $state = $history->owned($this->historyId, $this->leaseToken)->first();
        if ($state === null) {
            return;
        }
        $feed = MarketFeed::query()->with('market.exchange')->find($state->market_id);
        $candidate = $state->target_start_ms !== null;
        if (! config('history_backfill.enabled') || $feed === null
            || (! $candidate && $feed->selected_period !== $state->period)
            || ($demand = MarketDemand::source($feed->market)) === null) {
            $history->release($this->historyId, $this->leaseToken, ['status' => 'idle', 'reason' => 'inactive_feed']);

            return;
        }
        $market = $feed->market;
        $exchange = $market->exchange;
        $marketLock = Cache::lock('trademinator:market-feed:'.$state->market_id, 180);
        if (! $marketLock->get()) {
            $this->release(30);

            return;
        }
        $exchangeLock = Cache::lock('trademinator:history-exchange:'.$exchange->class, 180);
        $featureLock = Cache::lock('trademinator:features:'.hash('sha256', "$exchange->class|$market->symbol|$state->period"), 180);
        try {
            if (! $exchangeLock->get()) {
                $this->release(30);

                return;
            }
            if (! $featureLock->get()) {
                $this->release(30);

                return;
            }
            $deadline = microtime(true) + min(60, max(1, (int) config('history_backfill.max_seconds')));
            $metadata->assertUsable($exchange, spotOnly: false, symbol: $market->symbol);
            MarketDemand::started($demand);
            $timeframe = new CandleTimeframe;
            $exchanges->setExchange($exchange, ['timeout' => 15000], symbol: $market->symbol);
            $exchanges->prepareCandleMarket($market->symbol);
            if (! array_key_exists($state->period, $exchanges->periods())) {
                throw new NotSupported('The selected candle period is not supported by this exchange.');
            }
            $size = (int) config('history_backfill.page_size');
            if ($size < 1 || $size > 100) {
                throw new InvalidArgumentException('History page size must be between 1 and 100 candles.');
            }

            if ($state->before_ms === null) {
                $oldest = Ticker::query()->where('exchange', $exchange->class)->where('symbol', $market->symbol)
                    ->where('period', $state->period)->min('microtimestamp');
                if ($oldest === null) {
                    // Candidate periods do not have a live collector yet. Seed a
                    // recent closed page, then reuse the normal backward cursor.
                    $until = now()->getTimestampMs();
                    $from = $until;
                    for ($i = 0; $i < $size; $i++) {
                        $from = max(0, $timeframe->previous($from, $state->period));
                    }
                    $page = $exchanges->fetchHistoryPage($market->symbol, $state->period, $from, $until, $size);
                    $closed = [];
                    foreach ($page as $candle) {
                        $timestamp = (int) $candle['microtimestamp'];
                        if ($timestamp >= $from && $timestamp < $until
                            && $timeframe->next($timestamp, $state->period) <= $until) {
                            $closed[$timestamp] = $candle;
                        }
                    }
                    ksort($closed, SORT_NUMERIC);
                    if ($closed === []) {
                        $history->release($this->historyId, $this->leaseToken, [
                            'status' => 'paused', 'reason' => 'no_recent_history', 'next_attempt_at' => null,
                        ]);

                        return;
                    }
                    $tickers->saveTickers($exchange->class, $market->symbol, $state->period, array_values($closed));
                    $oldest = array_key_first($closed);
                }
                if ($timeframe->next((int) $oldest, $state->period) > now()->getTimestampMs()) {
                    $history->release($this->historyId, $this->leaseToken, ['reason' => 'waiting_for_live_history']);

                    return;
                }
                $state->before_ms = $state->oldest_candle_ms = (int) $oldest;
                $history->owned($this->historyId, $this->leaseToken)->update([
                    'before_ms' => $oldest, 'oldest_candle_ms' => $oldest,
                ]);
            }

            $requests = min(20, max(1, (int) config('history_backfill.requests_per_job')));
            for ($request = 0; $request < $requests && microtime(true) < $deadline; $request++) {
                $state = $history->owned($this->historyId, $this->leaseToken)->first();
                if ($state === null) {
                    return;
                }
                if ($state->target_start_ms !== null && $state->before_ms !== null
                    && (int) $state->before_ms <= (int) $state->target_start_ms) {
                    $history->release($this->historyId, $this->leaseToken, [
                        'status' => 'complete', 'reason' => 'target_reached', 'next_attempt_at' => null,
                    ]);

                    return;
                }
                if ((int) $state->before_ms <= 0) {
                    $history->release($this->historyId, $this->leaseToken, [
                        'status' => 'complete', 'reason' => 'unix_epoch', 'next_attempt_at' => null,
                    ]);

                    return;
                }
                if ($state->window_start_ms === null) {
                    $end = (int) $state->before_ms;
                    $start = $this->windowStart($timeframe, $state, $end, $size, $exchange->class);
                    $history->owned($this->historyId, $this->leaseToken)->update([
                        'window_start_ms' => $start, 'window_end_ms' => $end, 'next_since_ms' => $start, 'window_rows' => 0,
                    ]);
                    $state = $history->owned($this->historyId, $this->leaseToken)->first();
                }
                $since = (int) $state->next_since_ms;
                $until = $since;
                for ($i = 0; $i < $size && $until < $state->window_end_ms; $i++) {
                    $until = $timeframe->next($until, $state->period);
                }
                $until = min($until, (int) $state->window_end_ms);
                $page = $exchanges->fetchHistoryPage($market->symbol, $state->period, $since, $until, $size);
                $closed = [];
                foreach ($page as $candle) {
                    $timestamp = (int) $candle['microtimestamp'];
                    if ($timestamp >= $since && $timestamp < $until
                        && $timeframe->next($timestamp, $state->period) <= now()->getTimestampMs()) {
                        $closed[$timestamp] = $candle;
                    }
                }
                ksort($closed, SORT_NUMERIC);
                // A short exchange page may still have later candles. Resume after
                // its last candle; only an empty/out-of-range page scans to the bound.
                $next = $closed === [] ? $until : min($until, $timeframe->next(array_key_last($closed), $state->period));
                $changes = $this->progress($state, $closed, $next);
                $depth = null;
                if ($exchange->class === 'ndax' && $changes['status'] === 'paused' && $changes['reason'] === 'no_older_data') {
                    $latest = Ticker::query()->where('exchange', $exchange->class)->where('symbol', $market->symbol)
                        ->where('period', $state->period)->max('microtimestamp');
                    if ($latest !== null) {
                        $depth = app(HistoryDepth::class);
                        $older = $timeframe->previous((int) $changes['before_ms'], $state->period);
                        // Recent data alone is not evidence that the older history ends.
                        // Probe behind the empty windows before inferring a retention boundary.
                        $olderProbe = $older >= 0 ? $depth->recentProbe($state->period, $older) : null;
                        if ($olderProbe !== null && $exchanges->hasHistoricalData($market->symbol, $state->period,
                            $olderProbe['from'], $olderProbe['until'], $olderProbe['limit'])) {
                            $changes['status'] = 'active';
                            $changes['reason'] = null;
                            $changes['empty_windows'] = 0;
                        } else {
                            $probe = $depth->recentProbe($state->period, (int) $latest);
                            if ($exchanges->hasHistoricalData($market->symbol, $state->period,
                                $probe['from'], $probe['until'], $probe['limit'])) {
                                $changes['reason'] = 'exchange_history_boundary';
                            }
                        }
                    }
                }
                $saved = DB::transaction(function () use ($history, $tickers, $exchange, $market, $state, $closed, $changes): bool {
                    $owned = $history->owned($this->historyId, $this->leaseToken);
                    if ($owned->lockForUpdate()->first() === null) {
                        return false;
                    }
                    if ($closed !== []) {
                        $before = iterator_to_array($tickers->streamHistory($exchange->class, $market->symbol, $state->period,
                            array_key_first($closed), array_key_last($closed)));
                        $different = array_filter($closed, fn ($bar, $at) => ! isset($before[$at]) ||
                            ! HistoryChanges::sameBar($before[$at], $bar), ARRAY_FILTER_USE_BOTH);
                        if ($different !== []) {
                            $tickers->saveTickers($exchange->class, $market->symbol, $state->period, array_values($different));
                            app(HistoryChanges::class)->record($state->market_id, $state->period,
                                array_key_first($different), array_key_last($different), 'backfill');
                        }
                    }
                    $owned->update($changes);

                    return true;
                });
                if (! $saved) {
                    return;
                }
                if ($changes['reason'] === 'exchange_history_boundary'
                    && config('history_backfill.reselect_shallow_periods') && $depth !== null
                    && $feed->selected_period === $state->period) {
                    $stored = Ticker::query()->where('exchange', $exchange->class)->where('symbol', $market->symbol)
                        ->where('period', $state->period);
                    $oldest = (clone $stored)->min('microtimestamp');
                    $latest = (clone $stored)->max('microtimestamp');
                    if ($oldest !== null && $latest !== null
                        && ! $depth->spanIsSufficient($state->period, (int) $oldest, (int) $latest)) {
                        MarketFeed::query()->whereKey($state->market_id)->where('selected_period', $state->period)->update([
                            'selected_period' => null, 'selection_version' => 0, 'selection_next_attempt_at' => now(),
                            'selection_evaluation_cutoff_ms' => null, 'selection_health' => 'unverified', 'selection_health_reason' => null,
                            'status' => 'pending', 'next_pull_at' => now(),
                            'last_error' => 'Selected candle period has insufficient retrievable history; automatic reselection requested.',
                            'updated_at' => now(),
                        ]);
                    }
                }
                if ($changes['status'] === 'paused' || $changes['window_start_ms'] === null) {
                    $history->release($this->historyId, $this->leaseToken, ['status' => $changes['status']]);

                    return;
                }
            }
            $history->release($this->historyId, $this->leaseToken);
        } catch (Throwable $error) {
            $history->failure($this->historyId, $this->leaseToken, $error);
            report($error);
        } finally {
            $featureLock->release();
            $exchangeLock->release();
            $marketLock->release();
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(MarketHistoryBackfill::class)->failure($this->historyId, $this->leaseToken,
            $exception ?? new \RuntimeException('History worker failed before completing its page.'));
    }

    private function windowStart(CandleTimeframe $timeframe, stdClass $state, int $end, int $size, string $exchange): int
    {
        // Verified native Crypto.com pages. Keep candidate ranges, retry
        // windows and every other timeframe on their existing policies.
        if ($exchange === 'cryptocom' && $state->target_start_ms === null
            && in_array($state->period, ['30m', '1d'], true)) {
            $start = $end;
            for ($i = 0; $i < min(90, $size) && $start > 0; $i++) {
                $start = max(0, $timeframe->previous($start, $state->period));
            }

            return $start;
        }

        $previous = $timeframe->previous($end, $state->period);
        $start = max(0, min($end - 86_400_000, $previous));
        if ($previous > $end - 86_400_000) {
            if (! in_array($exchange, config('history_backfill.full_page_window_exchanges', []), true)
                || ($end - $previous) * $size <= 86_400_000) {
                return $start;
            }
            // An hourly/four-hour Bitso page can cover more than one day.
            // Start with one aligned candle so the window never exceeds its page size.
            $start = max(0, $previous);
        }

        // Batch up to one page or 30 calendar days, retaining candle alignment
        // and at least one complete candle even for longer periods.
        $floor = max(0, $end - 30 * 86_400_000, (int) ($state->target_start_ms ?? 0));
        for ($i = 1; $i < $size && $start > $floor; $i++) {
            $previous = $timeframe->previous($start, $state->period);
            if ($previous < $end - 30 * 86_400_000) {
                break;
            }
            $start = max(0, $previous);
        }

        return $start;
    }

    /** @param array<int, array<string, mixed>> $candles */
    private function progress(stdClass $state, array $candles, int $next): array
    {
        $rows = (int) $state->window_rows + count($candles);
        $finished = $next >= $state->window_end_ms;
        $empty = $finished ? ($rows === 0 ? $state->empty_windows + 1 : 0) : $state->empty_windows;
        $paused = $finished && $empty >= max(1, config('history_backfill.empty_windows_before_pause'));

        return [
            'before_ms' => $finished ? $state->window_start_ms : $state->before_ms,
            'oldest_candle_ms' => $candles === [] ? $state->oldest_candle_ms
                : min((int) $state->oldest_candle_ms, array_key_first($candles)),
            'window_start_ms' => $finished ? null : $state->window_start_ms,
            'window_end_ms' => $finished ? null : $state->window_end_ms,
            'next_since_ms' => $finished ? null : $next, 'window_rows' => $finished ? 0 : $rows,
            'candles_received' => $state->candles_received + count($candles),
            'empty_windows' => $empty, 'failures' => 0, 'last_error' => null,
            'status' => $paused ? 'paused' : 'active', 'reason' => $paused ? 'no_older_data' : null,
            'updated_at' => now(),
        ];
    }
}
