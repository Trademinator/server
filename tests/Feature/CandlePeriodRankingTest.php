<?php

use App\Domain\MarketData\CandlePeriodReevaluation;
use App\Jobs\BackfillMarketHistory;
use App\Jobs\SyncMarketCandles;
use App\Models\Exchange;
use App\Models\Market;
use App\Models\MarketFeed;
use App\Models\MarketSubscription;
use App\Models\User;
use App\Repositories\ExchangeRepository;
use App\Repositories\TickerRepository;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

use function Trademinator\Time\periods_to_seconds;

/** @return list<array<string, mixed>> */
function rankingCandles(string $period, array $lengths, int $days = 60): array
{
    $step = periods_to_seconds($period) * 1000;
    $count = (int) ($days * 86_400_000 / $step);
    $start = now()->getTimestampMs() - $days * 86_400_000;
    $candles = [];
    for ($run = 0; count($candles) < $count; $run++) {
        $up = $run % 2 === 1;
        for ($i = 0; $i < $lengths[$run % count($lengths)] && count($candles) < $count; $i++) {
            $candles[] = ['microtimestamp' => $start + count($candles) * $step,
                'open' => $up ? '111' : '101', 'close' => $up ? '112' : '100',
                'high' => '113', 'low' => '99', 'volume' => '5'];
        }
    }

    return $candles;
}

function rankingFeed(array $candles): MarketFeed
{
    config(['candle_period.periods' => array_keys($candles),
        'candle_period.evaluation_days' => 60, 'candle_period.fallback_days' => 30,
        // Old deployments may still contain this key; it must no longer impose a gate.
        'candle_period.minimum_candles' => 100,
        'candle_period.quality_threshold' => 0.7, 'candle_period.minimum_coverage' => 0.8,
        'candle_period.minimum_action_ratio' => 0.02,
        'candle_period.max_rejected_reversal_ratio' => 0.10]);
    $exchange = Exchange::query()->create(['name' => 'Binance', 'class' => 'binance', 'config' => '{}']);
    $market = Market::query()->create(['exchange_id' => $exchange->exchange_id, 'symbol' => 'XRP/USDC', 'tick_size' => '0.001']);
    MarketSubscription::query()->create(['user_id' => User::factory()->create()->user_id,
        'market_id' => $market->market_id, 'active' => true]);
    $feed = MarketFeed::query()->create(['market_id' => $market->market_id, 'selected_period' => '1m']);

    $exchangeRepository = Mockery::mock(ExchangeRepository::class);
    $exchangeRepository->shouldReceive('setExchange')->andReturnNull();
    $exchangeRepository->shouldReceive('periods')->andReturn(array_combine(array_keys($candles), array_keys($candles)));
    $exchangeRepository->shouldReceive('candleMarketMetadata')->andReturn(['taker' => 0.001]);
    $exchangeRepository->shouldReceive('hasHistoricalData')->andReturn(true);
    app()->instance(ExchangeRepository::class, $exchangeRepository);

    $tickers = Mockery::mock(TickerRepository::class);
    $tickers->shouldReceive('streamHistory')->andReturnUsing(function ($exchange, $symbol, $period, $fromMs, $toMs) use ($candles) {
        foreach ($candles[$period] as $candle) {
            if ($candle['microtimestamp'] >= $fromMs && $candle['microtimestamp'] <= $toMs) {
                yield $candle['microtimestamp'] => $candle;
            }
        }
    });
    app()->instance(TickerRepository::class, $tickers);

    return $feed;
}

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-11T00:00:00Z'));
    Queue::fake();
});

it('ranks every eligible period by median, then P95, then the shortest period', function (array $fourHour, array $daily, string $winner) {
    $feed = rankingFeed(['4h' => rankingCandles('4h', $fourHour), '1d' => rankingCandles('1d', $daily)]);
    $result = app(CandlePeriodReevaluation::class)->evaluate($feed, true);

    expect($result['selected_period'])->toBe($winner)
        ->and(array_column($result['attempts'], 'status'))->toBe(['passed', 'passed'])
        ->and(array_column($result['attempts'], 'days'))->toBe([60, 60])
        ->and($feed->fresh()->selected_period)->toBe('1m')
        ->and(DB::table('candle_period_selections')->count())->toBe(0);
    Queue::assertNothingPushed();
})->with([
    'higher median beats the first passing period' => [[2], [3], '1d'],
    'P95 resolves equal medians' => [[2], [2, 2, 2, 2, 4], '1d'],
    'daily alternating candles lose dynamically' => [[4], [1], '4h'],
    'shortest wins an exact tie' => [[2], [2], '4h'],
]);

it('allows 60 daily candles and one-candle runs without persisting redundant candle data', function () {
    $feed = rankingFeed(['1d' => rankingCandles('1d', [1])]);
    $result = app(CandlePeriodReevaluation::class)->evaluate($feed);

    expect($result['status'])->toBe('switched')
        ->and($result['current_period'])->toBe('1m')
        ->and($feed->fresh()->selected_period)->toBe('1d')
        ->and($result['run_p50'])->toBe(1.0)
        ->and($result['run_p95'])->toBe(1.0);
    $audit = json_decode(DB::table('candle_period_selections')->sole()->quality, true);
    expect($audit['sample_size'])->toBe(60)
        ->and(array_keys($audit['runs']))->toBe(['count', 'p50', 'p95'])
        ->and($audit['economic']['rejected_reversal_ratio'])->toBe(0)
        ->and($audit)->not->toHaveKeys(['candles', 'attempts', 'compare', 'consecutive', 'histogram'])
        ->and(DB::table('market_features')->count())->toBe(0);
});

it('prefers fewer fee rejections when both run percentiles tie', function () {
    $shorter = rankingCandles('4h', [1]);
    $shorter[3]['open'] = '99.1';
    $shorter[3]['close'] = '100.1';
    $feed = rankingFeed(['4h' => $shorter, '1d' => rankingCandles('1d', [1])]);
    $result = app(CandlePeriodReevaluation::class)->evaluate($feed, true);

    expect($result['selected_period'])->toBe('1d')
        ->and($result['attempts'][0]['status'])->toBe('passed')
        ->and($result['attempts'][0]['rejected_reversal_ratio'])->toBeGreaterThan(0)
        ->and($result['attempts'][1]['rejected_reversal_ratio'])->toBe(0);
});

it('keeps highly rejected reversals eligible and uses them to resolve otherwise equal candidates', function () {
    $noisy = rankingCandles('4h', [1]);
    foreach (range(3, 143, 2) as $index) {
        $noisy[$index]['open'] = '99.1';
        $noisy[$index]['close'] = '100.1';
    }
    $feed = rankingFeed(['4h' => $noisy, '1d' => rankingCandles('1d', [1])]);
    $result = app(CandlePeriodReevaluation::class)->evaluate($feed, true);

    expect($result['selected_period'])->toBe('1d')
        ->and($result['attempts'][0]['status'])->toBe('passed')
        ->and($result['attempts'][0]['rejected_reversal_ratio'])->toBeGreaterThan(0.10)
        ->and($result['attempts'][0]['buy_ratio'])->toBeGreaterThan(0.02)
        ->and($result['attempts'][0]['sell_ratio'])->toBeGreaterThan(0.02);
});

it('compares all fallback candidates over 90 days rather than mixing window lengths', function (bool $recentFlatFailure) {
    $samples = ['4h' => rankingCandles('4h', [4], 90), '1d' => rankingCandles('1d', [2], 90)];
    foreach ($samples as $period => &$candles) {
        // The recent repeated closes fail a higher quality floor; older, distinct closes lift the 90-day sample.
        $older = intdiv(count($candles), 3);
        for ($i = 0; $i < $older; $i++) {
            $candles[$i]['close'] = (string) ((float) $candles[$i]['close'] + $i * 0.001);
        }
        if ($recentFlatFailure && $period === '4h') {
            for ($i = $older; $i < $older + 44; $i++) {
                foreach (['open', 'high', 'low', 'close'] as $key) {
                    $candles[$i][$key] = '106';
                }
            }
        }
    }
    unset($candles);
    $feed = rankingFeed($samples);
    config(['candle_period.quality_threshold' => 0.85]);
    $result = app(CandlePeriodReevaluation::class)->evaluate($feed, true);

    expect($result['window_days'])->toBe(90)
        ->and($result['selected_period'])->toBe($recentFlatFailure ? '1d' : '4h')
        ->and(array_column($result['attempts'], 'days'))->toBe($recentFlatFailure ? [60, 60, 90] : [60, 60, 90, 90]);
    if ($recentFlatFailure) {
        expect($result['attempts'][0]['status'])->toBe('flat_failed');
    }
})->with([false, true]);

it('evaluates the remaining candidates but retains the selection until missing history is resolved', function (bool $dryRun) {
    $feed = rankingFeed(['4h' => [], '1d' => rankingCandles('1d', [2])]);
    config(['queue.default' => 'database']);
    $result = app(CandlePeriodReevaluation::class)->evaluate($feed, $dryRun);

    expect($result['status'])->toBe($dryRun ? 'needs_backfill' : 'pending')
        ->and(array_column($result['attempts'], 'status'))->toBe(['needs_backfill', 'passed'])
        ->and($result['selected_period'])->toBeNull()
        ->and($feed->fresh()->selected_period)->toBe('1m')
        ->and(DB::table('candle_period_selections')->count())->toBe(0);
    if ($dryRun) {
        Queue::assertNothingPushed();
        expect(DB::table('market_history_backfills')->count())->toBe(0);
    } else {
        expect(DB::table('market_history_backfills')->where('period', '4h')->exists())->toBeTrue();
        Queue::assertPushed(BackfillMarketHistory::class, 1);
    }
})->with([true, false]);

it('ranks the lower quartile before the median swing when run continuity ties', function () {
    $daily = rankingCandles('1d', [1]);
    foreach ($daily as $i => &$candle) {
        if ($i % 2 === 1) {
            $candle['open'] = $i < 20 ? '101' : '117';
            $candle['close'] = $i < 20 ? '102' : '118';
        }
        $candle['high'] = '119';
    }
    unset($candle);
    $feed = rankingFeed(['4h' => rankingCandles('4h', [1]), '1d' => $daily]);
    $result = app(CandlePeriodReevaluation::class)->evaluate($feed, true);

    expect($result['selected_period'])->toBe('4h');
    expect($result['attempts'][0]['swings']['p25'])->toBeGreaterThan($result['attempts'][1]['swings']['p25']);
    expect($result['attempts'][0]['swings']['p50'])->toBeLessThan($result['attempts'][1]['swings']['p50']);
});

it('uses the median swing when run continuity and lower quartiles tie', function () {
    $daily = rankingCandles('1d', [1]);
    foreach ($daily as $i => &$candle) {
        if ($i % 2 === 1 && $i >= 32) {
            $candle['open'] = '117';
            $candle['close'] = '118';
        }
        $candle['high'] = '119';
    }
    unset($candle);
    $feed = rankingFeed(['4h' => rankingCandles('4h', [1]), '1d' => $daily]);
    $result = app(CandlePeriodReevaluation::class)->evaluate($feed, true);

    expect($result['selected_period'])->toBe('1d');
    expect($result['attempts'][0]['swings']['p25'])->toBe($result['attempts'][1]['swings']['p25']);
    expect($result['attempts'][0]['swings']['p50'])->toBeLessThan($result['attempts'][1]['swings']['p50']);
});

it('queues one bounded refresh for a completed but stale candidate and retains the current period', function (bool $dryRun) {
    $stale = array_slice(rankingCandles('4h', [3]), 0, -12);
    $feed = rankingFeed(['4h' => $stale, '1d' => rankingCandles('1d', [1])]);
    config(['queue.default' => 'database']);
    DB::table('market_history_backfills')->insert([
        'history_id' => (string) Str::uuid7(), 'market_id' => $feed->market_id,
        'period' => '4h', 'status' => 'complete', 'reason' => 'target_reached',
        'before_ms' => now()->subDays(90)->getTimestampMs(), 'target_start_ms' => now()->subDays(90)->getTimestampMs(),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $evaluation = app(CandlePeriodReevaluation::class);
    $result = $evaluation->evaluate($feed, $dryRun);
    $evaluation->evaluate($feed, $dryRun, true);

    expect($result['status'])->toBe($dryRun ? 'needs_backfill' : 'pending');
    expect(array_column($result['attempts'], 'status'))->toBe(['needs_refresh', 'passed']);
    expect($feed->fresh()->selected_period)->toBe('1m');
    expect(DB::table('candle_period_selections')->count())->toBe(0);
    expect(DB::table('market_history_backfills')->sole()->status)->toBe('complete');
    if ($dryRun) {
        Queue::assertNothingPushed();
        expect($feed->fresh()->selection_next_attempt_at)->toBeNull();
    } else {
        Queue::assertPushed(SyncMarketCandles::class, 1);
        Queue::assertPushed(SyncMarketCandles::class, fn ($job): bool => $job->period === '4h' && $job->from === intdiv($stale[array_key_last($stale)]['microtimestamp'], 1000)
            && $job->to === now()->getTimestamp() && $job->queue === config('history_backfill.queue')
            && $job->candidateLockOwner !== null);
        expect($feed->fresh()->selection_next_attempt_at->getTimestamp())->toBe(now()->addMinutes(15)->getTimestamp());
    }
})->with([true, false]);

it('selects the stronger candidate after its recent candles become available', function () {
    $complete = ['4h' => rankingCandles('4h', [3]), '1d' => rankingCandles('1d', [1])];
    $feed = rankingFeed(['4h' => array_slice($complete['4h'], 0, -12), '1d' => $complete['1d']]);
    config(['queue.default' => 'database']);
    $pending = app(CandlePeriodReevaluation::class)->evaluate($feed);
    expect($pending['status'])->toBe('pending');
    Queue::assertPushed(SyncMarketCandles::class, 1);

    $tickers = Mockery::mock(TickerRepository::class);
    $tickers->shouldReceive('streamHistory')->andReturnUsing(function ($exchange, $symbol, $period) use ($complete) {
        yield from $complete[$period];
    });
    app()->instance(TickerRepository::class, $tickers);
    $result = app(CandlePeriodReevaluation::class)->evaluate($feed, force: true);

    expect($result['status'])->toBe('switched');
    expect($feed->fresh()->selected_period)->toBe('4h');
    expect($feed->fresh()->selection_version)->toBe(CandlePeriodReevaluation::VERSION);
    $audit = json_decode(DB::table('candle_period_selections')->sole()->quality, true);
    expect($audit['economic']['swings']['count'])->toBeGreaterThan(0);
    expect($audit['economic']['swings'])->not->toHaveKeys(['samples', 'candles', 'movements']);
});

it('retries due current-version feeds and prints finalized swing statistics', function () {
    $feed = rankingFeed(['1d' => rankingCandles('1d', [1])]);
    $feed->forceFill(['selection_version' => CandlePeriodReevaluation::VERSION, 'selection_next_attempt_at' => now()->subMinute()])->save();
    $status = Artisan::call('trademinator:evaluate-candle-period', [
        '--exchange' => 'binance', '--pair' => 'XRP/USDC', '--outdated-only' => true, '--dry-run' => true,
    ]);

    expect($status)->toBe(0);
    expect(Artisan::output())->toContain('Finalized Action swings')
        ->toContain('P25 surplus/fee')->toContain('RT fee')->toContain('would_switch');
    Queue::assertNothingPushed();
    expect($feed->fresh()->selected_period)->toBe('1m');
});

it('rejects a stale shorter candidate when even every missing candle being non-flat cannot save it', function (bool $dryRun) {
    $short = array_slice(rankingCandles('1h', [1]), 0, -3);
    foreach ($short as &$candle) {
        $candle['open'] = $candle['high'] = $candle['low'] = $candle['close'] = '106';
    }
    unset($candle);
    $current = rankingCandles('4h', [1]);
    foreach ($current as &$candle) {
        $candle['open'] = $candle['high'] = $candle['low'] = $candle['close'] = '106';
    }
    unset($candle);
    $feed = rankingFeed(['1h' => $short, '4h' => $current, '1d' => rankingCandles('1d', [2])]);
    $feed->update(['selected_period' => '4h']);
    config(['queue.default' => 'database', 'candle_period.selection_version' => 99]);

    $result = app(CandlePeriodReevaluation::class)->evaluate($feed, $dryRun);

    expect($result['status'])->toBe($dryRun ? 'would_switch' : 'switched')
        ->and($result['selected_period'])->toBe('1d');
    expect($result['attempts'][0]['status'])->toBe('flat_failed')
        ->and($result['attempts'][0]['flat_evidence'])->toBe('lower_bound')
        ->and($result['attempts'][0]['flat_lower_bound'])->toBeGreaterThan(0.99);
    expect($feed->fresh()->selected_period)->toBe($dryRun ? '4h' : '1d');
    if (! $dryRun) {
        expect($feed->fresh()->selection_version)->toBe(7)
            ->and($feed->fresh()->selection_health)->toBe('healthy');
        $audit = json_decode(DB::table('candle_period_selections')->sole()->quality, true);
        expect($audit['selection_version'])->toBe(7);
    }
    Queue::assertNothingPushed();
})->with([true, false]);

it('does not reject partial history based only on a high observed flat share', function () {
    $partial = array_slice(rankingCandles('4h', [1]), -1);
    $partial[0]['open'] = $partial[0]['high'] = $partial[0]['low'] = $partial[0]['close'] = '106';
    $feed = rankingFeed(['4h' => $partial, '1d' => rankingCandles('1d', [2])]);

    $result = app(CandlePeriodReevaluation::class)->evaluate($feed, true);

    expect($result['attempts'][0]['status'])->toBe('needs_backfill')
        ->and($result['attempts'][0]['true_flat_ratio'])->toEqual(1.0)
        ->and($result['attempts'][0]['flat_lower_bound'])->toBeLessThan(0.10);
    expect($result['status'])->toBe('needs_backfill');
    Queue::assertNothingPushed();
});

it('rejects a recent deterioration even when the full sixty-day flat ratio passes', function () {
    $current = rankingCandles('4h', [1]);
    for ($i = count($current) - 8; $i < count($current); $i++) {
        $current[$i]['open'] = $current[$i]['high'] = $current[$i]['low'] = $current[$i]['close'] = '106';
    }
    $feed = rankingFeed(['4h' => $current, '1d' => rankingCandles('1d', [2])]);
    $feed->update(['selected_period' => '4h']);

    $result = app(CandlePeriodReevaluation::class)->evaluate($feed, true);

    expect($result['selected_period'])->toBe('1d')
        ->and($result['selection_health'])->toBe('degraded');
    expect($result['attempts'][0]['true_flat_ratio'])->toBeLessThan(0.10)
        ->and($result['attempts'][0]['recent_true_flat_ratio'])->toBeGreaterThan(0.10)
        ->and($result['attempts'][0]['flat_failure_window'])->toBe('recent');
    expect($feed->fresh()->selection_health)->toBe('unverified');
    Queue::assertNothingPushed();
});

it('retains a degraded feed while a viable candidate is genuinely pending and freezes the comparison cutoff', function () {
    $current = rankingCandles('4h', [1]);
    foreach ($current as &$candle) {
        $candle['open'] = $candle['high'] = $candle['low'] = $candle['close'] = '106';
    }
    unset($candle);
    $daily = rankingCandles('1d', [2]);
    $feed = rankingFeed(['4h' => $current, '1d' => array_slice($daily, 0, -2)]);
    $feed->update(['selected_period' => '4h', 'selection_health' => 'healthy']);
    config(['queue.default' => 'database']);
    $evaluation = app(CandlePeriodReevaluation::class);
    $firstCutoff = now()->getTimestampMs();

    $pending = $evaluation->evaluate($feed);

    expect($pending['status'])->toBe('pending')
        ->and($pending['selection_health'])->toBe('degraded');
    expect($feed->fresh()->selected_period)->toBe('4h')
        ->and($feed->fresh()->selection_health)->toBe('degraded')
        ->and($feed->fresh()->selection_health_reason)->toBe('flat_failed')
        ->and($feed->fresh()->selection_evaluation_cutoff_ms)->toBe($firstCutoff);
    Queue::assertPushed(SyncMarketCandles::class, 1);

    $this->travel(15)->minutes();
    $evaluation->evaluate($feed->fresh());
    expect($feed->fresh()->selection_evaluation_cutoff_ms)->toBe($firstCutoff);

    $tickers = Mockery::mock(TickerRepository::class);
    $tickers->shouldReceive('streamHistory')->andReturnUsing(function ($exchange, $symbol, $period, $from, $to) use ($current, $daily, $firstCutoff) {
        expect($to)->toBe($firstCutoff);
        yield from $period === '4h' ? $current : $daily;
    });
    app()->instance(TickerRepository::class, $tickers);
    $result = app(CandlePeriodReevaluation::class)->evaluate($feed->fresh(), force: true);

    expect($result['status'])->toBe('switched')
        ->and($feed->fresh()->selected_period)->toBe('1d')
        ->and($feed->fresh()->selection_health)->toBe('healthy')
        ->and($feed->fresh()->selection_evaluation_cutoff_ms)->toBeNull()
        ->and($feed->fresh()->selection_health_reason)->toBeNull();
});

it('expires an abandoned evaluation cutoff rather than accepting arbitrarily stale evidence', function () {
    $feed = rankingFeed(['4h' => [], '1d' => rankingCandles('1d', [2])]);
    $feed->update(['selection_evaluation_cutoff_ms' => now()->subHours(25)->getTimestampMs()]);
    config(['queue.default' => 'database']);
    $newCutoff = now()->getTimestampMs();

    $result = app(CandlePeriodReevaluation::class)->evaluate($feed);

    expect($result['status'])->toBe('pending')
        ->and($feed->fresh()->selection_evaluation_cutoff_ms)->toBe($newCutoff);
    Queue::assertPushed(BackfillMarketHistory::class, 1);
});

it('periodically reevaluates a successful current-version selection only when due', function (int $age, bool $deferred, bool $due) {
    $feed = rankingFeed(['1d' => rankingCandles('1d', [2])]);
    $checked = now()->subHours($age);
    $feed->update(['selected_period' => '1d', 'selection_version' => 7, 'selection_health' => 'healthy',
        'selection_checked_at' => $checked, 'selection_next_attempt_at' => $deferred ? now()->addMinutes(15) : null]);

    $exit = Artisan::call('trademinator:evaluate-candle-period', ['--outdated-only' => true]);

    expect($exit)->toBe(0);
    expect(DB::table('candle_period_selections')->count())->toBe($due ? 1 : 0);
    expect($feed->fresh()->selection_checked_at->getTimestamp())->toBe($due ? now()->getTimestamp() : $checked->getTimestamp());
    Queue::assertNothingPushed();
})->with([[25, false, true], [23, false, false], [25, true, false]]);
