<?php

namespace App\Domain\MarketData;

use App\Domain\Features\FeatureEngine;
use App\Domain\Intelligence\ModelStore;
use App\Models\Market;
use App\Models\MarketFeature;
use App\Models\MarketSignal;
use App\Repositories\TickerRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class MarketChart
{
    public function __construct(private CandleTimeframe $timeframe, private TickerRepository $tickers) {}

    /**
     * A selected feed alone does not establish a winning Action model.
     * Read the published heads together and retain the last supported period
     * for markets without one. Reports never leave this service.
     *
     * @param  iterable<Market>  $markets
     * @return array<string, array{period:?string,has_winner:bool,report:?array}>
     */
    public function clientPeriods(iterable $markets): array
    {
        $keys = [];
        foreach ($markets as $market) {
            $period = $market->feed?->selected_period;
            $keys[$market->getKey()] = in_array($period, CandleTimeframe::SUPPORTED, true)
                ? ModelStore::marketKey($market->exchange->class, $market->symbol, $period) : null;
        }

        $ready = [];
        foreach (array_chunk(array_filter($keys), 100) as $chunk) {
            $heads = DB::table('intelligence_heads as heads')
                ->join('intelligence_models as models', 'models.model_id', '=', 'heads.model_id')
                ->whereColumn('heads.market_key', 'models.market_key')->whereIn('heads.market_key', $chunk)
                ->select('heads.market_key')->selectRaw(ModelStore::readinessReportSql('models.report').' as report')->get();
            foreach ($heads as $head) {
                $report = json_decode($head->report, true, flags: JSON_THROW_ON_ERROR);
                if (ModelStore::isReadyReport($report)) {
                    $ready[$head->market_key] = $report;
                }
            }
        }

        $selection = [];
        $missing = [];
        foreach ($keys as $id => $key) {
            $report = $ready[$key] ?? null;
            if ($report === null) {
                $missing[] = $id;
            }
            $selection[$id] = ['period' => $report['period'] ?? null, 'has_winner' => $report !== null, 'report' => $report];
        }
        foreach (array_chunk($missing, 100) as $ids) {
            $prior = MarketSignal::query()->select('period')->whereColumn('market_signals.market_id', 'markets.market_id')
                ->whereNotNull('model_id')->whereIn('reason', ['supported', 'degraded_action_only'])
                ->whereIn('period', CandleTimeframe::SUPPORTED)->where('recorded_at_ms', '<=', now()->getTimestampMs())
                ->orderByDesc('recorded_at_ms')->orderByDesc('market_signal_id')->limit(1);
            $rows = Market::query()->whereKey($ids)->select('market_id')->selectSub($prior, 'last_period')->get();
            foreach ($rows as $row) {
                $selection[$row->getKey()]['period'] = $row->last_period;
            }
        }

        return $selection;
    }

    /**
     * Preserve decimal OHLCV as text. Read only closed bars strictly before the cursor.
     *
     * @param  array{period:string,has_winner:bool,report:?array}  $selection
     */
    public function clientPage(Market $market, array $selection, bool $owner, int $before, int $count): array
    {
        $period = $selection['period'];
        $now = now()->getTimestampMs();
        $until = $before > 0 ? min($before, $now) : $now;
        $timestamps = $this->tickers->pageTimestamps(
            $market->exchange->class, $market->symbol, $period, 'latest', null, $until - 1, $count + 2
        );
        $candles = [];
        foreach ($this->rows($market, $period, $timestamps) as $time => $bar) {
            if ($this->timeframe->next($time, $period) <= $now && $this->valid($time, $bar)) {
                $candles[] = [$time, (string) $bar['open'], (string) $bar['high'], (string) $bar['low'],
                    (string) $bar['close'], (string) $bar['volume']];
            }
        }
        $result = [
            'api_version' => 1, 'exchange' => $market->exchange->class, 'symbol' => $market->symbol,
            'period' => $period, 'has_winner' => $selection['has_winner'], 'owner' => $owner,
            'candles' => array_slice($candles, -$count), 'has_older' => count($candles) > $count || count($timestamps) === $count + 2,
            'indicators' => [],
        ];
        if ($owner && $selection['has_winner']) {
            $report = $selection['report'];
            $result['algorithm'] = $report['action']['algorithmic']['algorithm'] ?? null;
            $result['indicators'] = $this->indicatorSeries($market, $period, array_column($result['candles'], 0), $report['keys']);
        }

        return $result;
    }

    /**
     * Project the model's inputs from persisted FeatureEngine data. Missing
     * measurements stay missing; never rebuild proprietary input with defaults.
     *
     * @return list<array{name:string,pane:int,values:list<array{int,float}>}>
     */
    private function indicatorSeries(Market $market, string $period, array $times, array $keys): array
    {
        $wanted = [];
        foreach ($keys as $key) {
            $inputs = match ($key) {
                'trend.ema_3_12', 'trend.direction' => ['ema(3,close)', 'ema(12,close)'],
                'momentum.rsi_3' => ['rsi(3)'],
                'momentum.rsi_14' => ['rsi(14)'],
                'momentum.cci_20' => ['cci(20)'],
                'momentum.stoch_rsi_14' => ['stoch_rsi(14,14)'],
                'volatility.atrp_3' => ['atrp(3)'],
                'volatility.atrp_14' => ['atrp(14)'],
                'return.4', 'return.12' => ['return('.substr($key, 7).',close)'],
                'return.24h', 'return.7d', 'return.30d' => ['return('.substr($key, 7).')'],
                default => [],
            };
            foreach ($inputs as $name) {
                $wanted[$name] = ['name' => $name, 'pane' => str_starts_with($name, 'ema(') ? 0 : 1, 'values' => []];
            }
        }
        if (! $wanted || ! $times) {
            return [];
        }

        $rows = MarketFeature::query()->where('exchange', $market->exchange->class)->where('symbol', $market->symbol)
            ->where('period', $period)->where('version', FeatureEngine::VERSION)->whereIn('microtimestamp', $times)
            ->where('available_at_ms', '<=', now()->getTimestampMs())->orderBy('microtimestamp')->get(['microtimestamp', 'payload']);
        foreach ($rows as $row) {
            $values = $row->payload['indicators'] ?? [];
            foreach ($wanted as $name => $item) {
                $value = $values[$name] ?? null;
                if (is_numeric($value) && is_finite((float) $value)) {
                    $wanted[$name]['values'][] = [$row->microtimestamp, (float) $value];
                }
            }
        }

        return array_values(array_filter($wanted, fn (array $series): bool => $series['values'] !== []));
    }

    public function data(Market $market, int $limit = 360): array
    {
        $period = $market->feed?->selected_period;
        $now = now()->getTimestampMs();
        $data = ['period' => $period, 'series' => [], 'signals' => [], 'stale' => true, 'gaps' => 0,
            'invalid_candles' => 0, 'last_closed_at_ms' => null, 'checked_at_ms' => $now,
            'has_older' => false, 'has_newer' => false];
        if (! in_array($period, CandleTimeframe::SUPPORTED, true)) {
            return $data;
        }
        $limit = max(2, min(720, $limit));
        $timestamps = $this->tickers->pageTimestamps(
            $market->exchange->class, $market->symbol, $period, 'latest', null, $now, $limit + 1
        );
        $data['has_older'] = count($timestamps) > $limit;
        $rows = $this->rows($market, $period, $timestamps);

        $last = null;
        foreach ($rows as $time => $raw) {
            $closeAt = $this->timeframe->next($time, $period);
            if ($closeAt > $now) {
                continue;
            }
            if (! $this->valid($time, $raw)) {
                $data['invalid_candles']++;

                continue;
            }
            if ($last !== null && $this->timeframe->next($last, $period) !== $time) {
                $data['gaps']++;
            }
            $last = $time;
            $data['series'][] = ['time' => intdiv($time, 1000), 'open' => (float) $raw['open'], 'high' => (float) $raw['high'],
                'low' => (float) $raw['low'], 'close' => (float) $raw['close'], 'volume' => (float) $raw['volume']];
            $data['last_closed_at_ms'] = $closeAt;
        }
        $data['series'] = array_slice($data['series'], -$limit);
        if ($data['last_closed_at_ms'] !== null) {
            $staleAt = $data['last_closed_at_ms'];
            for ($i = 0; $i < config('intelligence.max_signal_age_periods'); $i++) {
                $staleAt = $this->timeframe->next($staleAt, $period);
            }
            $data['stale'] = $now >= $staleAt;
        }
        if ($data['series'] !== [] && $limit > 60) {
            $firstOpen = $data['series'][0]['time'] * 1000;
            $lastOpen = $data['series'][array_key_last($data['series'])]['time'] * 1000;
            $data['signals'] = $this->signals($market, $period,
                $this->timeframe->next($firstOpen, $period),
                $this->timeframe->next($lastOpen, $period), 900);
        }

        return $data;
    }

    public function page(Market $market, string $direction, ?int $anchorMs, int $untilMs, int $limit = 90): array
    {
        $period = $market->feed?->selected_period;
        $data = ['period' => $period, 'series' => [], 'signals' => [], 'gaps' => 0, 'invalid_candles' => 0,
            'checked_at_ms' => now()->getTimestampMs(), 'has_older' => false, 'has_newer' => false];
        if (! in_array($period, CandleTimeframe::SUPPORTED, true)) {
            return $data;
        }

        $limit = max(2, min(360, $limit));
        $pageDirection = in_array($direction, ['older', 'newer'], true) ? $direction : 'initial';
        $timestamps = $this->tickers->pageTimestamps(
            $market->exchange->class, $market->symbol, $period, $pageDirection, $anchorMs, $untilMs - 1, $limit + 1
        );
        $extra = count($timestamps) > $limit;

        if ($pageDirection === 'older') {
            $timestamps = array_slice($timestamps, -$limit);
            $data['has_older'] = $extra;
            $data['has_newer'] = true;
        } elseif ($pageDirection === 'newer') {
            $timestamps = array_slice($timestamps, 0, $limit);
            $data['has_older'] = true;
            $data['has_newer'] = $extra;
        } else {
            $timestamps = array_slice($timestamps, 0, $limit);
            $data['has_newer'] = $extra;
        }

        $last = null;
        foreach ($this->rows($market, $period, $timestamps) as $time => $raw) {
            if ($this->timeframe->next($time, $period) > $untilMs) {
                continue;
            }
            if (! $this->valid($time, $raw)) {
                $data['invalid_candles']++;

                continue;
            }
            if ($last !== null && $this->timeframe->next($last, $period) !== $time) {
                $data['gaps']++;
            }
            $last = $time;
            $data['series'][] = ['time' => intdiv($time, 1000), 'open' => (float) $raw['open'], 'high' => (float) $raw['high'],
                'low' => (float) $raw['low'], 'close' => (float) $raw['close'], 'volume' => (float) $raw['volume']];
        }

        if ($data['series'] !== []) {
            $from = $data['series'][0]['time'] * 1000;
            $data['signals'] = $this->signals($market, $period,
                $this->timeframe->next($from, $period),
                min($this->timeframe->next($data['series'][array_key_last($data['series'])]['time'] * 1000, $period), $untilMs),
                900);
        }

        return $data;
    }

    /**
     * The historical candle itself, not a transient UI state, is the source
     * of truth. Only select JSON metadata needed by the chart leaves the Server.
     */
    private function signals(Market $market, string $period, int $fromCloseMs, int $toCloseMs, int $limit): array
    {
        if ($toCloseMs < $fromCloseMs) {
            return [];
        }

        return MarketSignal::query()->where('market_id', $market->market_id)
            ->where('period', $period)->whereBetween('decision_at_ms', [$fromCloseMs, $toCloseMs])
            ->where('recorded_at_ms', '<=', now()->getTimestampMs())
            ->whereIn('reason', ['supported', 'degraded_action_only', 'degraded_outcome_only'])
            ->orderBy('decision_at_ms')->orderBy('recorded_at_ms')->orderBy('market_signal_id')
            ->limit($limit)->get(['market_signal_id', 'recorded_at_ms', 'decision_at_ms',
                'action', 'reason', 'payload'])
            ->map(function (MarketSignal $signal) use ($period): array {
                $payload = $signal->payload ?? [];
                $action = $payload['scoring']['action'] ?? $payload['action_knn'] ?? [];
                // Exclude optional CoinGecko fusion: this overlay shows the core Outcome prediction.
                $outcome = $payload['scoring']['outcome_core'] ?? $payload['outcome_knn'] ?? [];
                $sourceOpen = $this->timeframe->previous((int) $signal->decision_at_ms, $period);
                $horizon = max(0, min(512, (int) ($payload['horizon_candles'] ?? 0)));
                $endOpen = $sourceOpen;
                for ($i = 0; $i < $horizon; $i++) {
                    $endOpen = $this->timeframe->next($endOpen, $period);
                }

                return [
                    'id' => $signal->getKey(),
                    'recorded_at_ms' => $signal->recorded_at_ms,
                    'decision_at_ms' => $signal->decision_at_ms,
                    'action' => $signal->action, 'reason' => $signal->reason,
                    'source_time' => intdiv($sourceOpen, 1000),
                    'horizon_candles' => $horizon,
                    'horizon_end_time' => $horizon ? intdiv($endOpen, 1000) : null,
                    'action_prediction' => $action['action'] ?? null,
                    'action_reason' => $action['reason'] ?? null,
                    'outcome_prediction' => $outcome['outcome'] ?? null,
                    'outcome_reason' => $outcome['reason'] ?? null,
                ];
            })->values()->all();
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(Market $market, string $period, array $timestamps): array
    {
        if ($timestamps === []) {
            return [];
        }

        // Shared market OHLCV, never user-specific training labels or Client reports.
        // Recent candles get a short TTL so exchange repairs surface promptly.
        $key = 'trademinator:chart:ohlcv:v1:'.hash('sha256', json_encode([
            $market->market_id, $market->exchange->class, $market->symbol,
            $period, $timestamps,
        ], JSON_THROW_ON_ERROR));
        $ttl = max($timestamps) < now()->getTimestampMs() - 86_400_000 ? 600 : 45;

        return Cache::remember($key, $ttl, function () use ($market, $period, $timestamps): array {
            $wanted = array_fill_keys($timestamps, true);
            $rows = [];
            foreach ($this->tickers->streamHistory(
                $market->exchange->class, $market->symbol, $period,
                min($timestamps), max($timestamps)
            ) as $timestamp => $payload) {
                if (isset($wanted[$timestamp])) {
                    $rows[$timestamp] = $payload;
                }
            }

            return $rows;
        });
    }

    private function valid(int $time, array $raw): bool
    {
        $valid = $time >= 0 && $time % 1000 === 0;
        foreach (['open', 'high', 'low', 'close', 'volume'] as $field) {
            $valid = $valid && is_numeric($raw[$field] ?? null) && is_finite((float) $raw[$field]);
        }

        return $valid && min($raw['open'], $raw['low'], $raw['close']) > 0 && $raw['volume'] >= 0
            && $raw['high'] >= max($raw['open'], $raw['close']) && $raw['low'] <= min($raw['open'], $raw['close']);
    }
}
