<?php

use App\Domain\Intelligence\BackfillIntelligence;
use App\Domain\MarketData\ExchangeMetadata;
use App\Domain\MarketData\MarketHistoryBackfill;
use App\Jobs\BackfillMarketHistory;
use App\Jobs\RebuildBackfilledIntelligence;
use App\Models\Exchange;
use App\Models\Market;
use App\Models\MarketFeed;
use App\Models\MarketSubscription;
use App\Models\User;
use App\Repositories\ExchangeRepository;
use App\Repositories\TickerRepository;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

function boundaryCandle(int $timestamp): array
{
    return ['microtimestamp' => $timestamp, 'open' => '100', 'high' => '102', 'low' => '99', 'close' => '101', 'volume' => '10'];
}

function boundaryFeed(int $oldest, string $period = '1h', string $symbol = 'BTC/USD'): MarketFeed
{
    $exchange = Exchange::query()->create(['name' => 'NDAX', 'class' => 'ndax', 'config' => '{}']);
    $market = Market::query()->create(['exchange_id' => $exchange->exchange_id, 'symbol' => $symbol, 'tick_size' => '0.01']);
    MarketSubscription::query()->create(['user_id' => User::factory()->create()->user_id, 'market_id' => $market->market_id, 'active' => true]);
    $feed = MarketFeed::query()->create(['market_id' => $market->market_id, 'selected_period' => $period,
        'status' => 'ready', 'next_pull_at' => now()->addHour()]);
    app(TickerRepository::class)->saveTickers('ndax', $symbol, $period, [boundaryCandle($oldest)]);

    return $feed;
}

function boundaryClaim(): BackfillMarketHistory
{
    expect(app(MarketHistoryBackfill::class)->dispatchDue())->toBe(1);
    $state = DB::table('market_history_backfills')->whereNotNull('lease_token')->first();

    return new BackfillMarketHistory($state->history_id, $state->lease_token);
}

it('confirms an exchange retention boundary with recent data and requests a safer period reselection', function () {
    $this->travelTo('2026-09-29 00:00:00 UTC');
    config(['queue.default' => 'database', 'history_backfill.enabled' => true,
        'history_backfill.empty_windows_before_pause' => 1, 'history_backfill.minimum_days' => 7,
        'history_backfill.depth_probe_candles' => 3, 'history_backfill.reselect_shallow_periods' => true]);
    $oldest = strtotime('2026-09-28 00:00:00 UTC') * 1000;
    $feed = boundaryFeed($oldest);
    Bus::fake([BackfillMarketHistory::class, RebuildBackfilledIntelligence::class]);

    $repository = Mockery::mock(ExchangeRepository::class);
    $repository->shouldReceive('setExchange')->once();
    $repository->shouldReceive('prepareCandleMarket')->once()->with('BTC/USD');
    $repository->shouldReceive('periods')->once()->andReturn(['1h' => '1h']);
    $repository->shouldReceive('fetchHistoryPage')->once()->andReturn([]);
    $repository->shouldReceive('hasHistoricalData')->twice()->andReturn(false, true);
    $metadata = Mockery::mock(ExchangeMetadata::class);
    $metadata->shouldReceive('assertUsable')->once()->andReturn([]);

    boundaryClaim()->handle(app(MarketHistoryBackfill::class), $repository, app(TickerRepository::class),
        $metadata, app(BackfillIntelligence::class));

    $this->assertDatabaseHas('market_history_backfills', [
        'market_id' => $feed->market_id, 'period' => '1h', 'status' => 'paused',
        'reason' => 'exchange_history_boundary', 'oldest_candle_ms' => $oldest,
    ]);
    $feed->refresh();
    expect($feed->selected_period)->toBeNull()
        ->and($feed->status)->toBe('pending')
        ->and($feed->next_pull_at)->not->toBeNull()
        ->and($feed->last_error)->toContain('insufficient retrievable history');
});

it('does not pause or reselect when a probe finds candles behind empty windows', function () {
    $this->travelTo('2026-09-29 00:00:00 UTC');
    config(['queue.default' => 'database', 'history_backfill.enabled' => true,
        'history_backfill.empty_windows_before_pause' => 1, 'history_backfill.depth_probe_candles' => 3]);
    $oldest = strtotime('2026-09-28 UTC') * 1000;
    $feed = boundaryFeed($oldest);
    Bus::fake([BackfillMarketHistory::class, RebuildBackfilledIntelligence::class]);
    $repository = Mockery::mock(ExchangeRepository::class);
    $repository->shouldReceive('setExchange')->once();
    $repository->shouldReceive('prepareCandleMarket')->once();
    $repository->shouldReceive('periods')->once()->andReturn(['1h' => '1h']);
    $repository->shouldReceive('fetchHistoryPage')->once()->andReturn([]);
    $repository->shouldReceive('hasHistoricalData')->once()
        ->with('BTC/USD', '1h', $oldest - 27 * 3600000, $oldest - 24 * 3600000, 3)
        ->andReturn(true);
    $metadata = Mockery::mock(ExchangeMetadata::class);
    $metadata->shouldReceive('assertUsable')->once()->andReturn([]);

    boundaryClaim()->handle(app(MarketHistoryBackfill::class), $repository, app(TickerRepository::class),
        $metadata, app(BackfillIntelligence::class));

    $this->assertDatabaseHas('market_history_backfills', [
        'market_id' => $feed->market_id, 'status' => 'active', 'reason' => null,
        'before_ms' => $oldest - 86400000, 'empty_windows' => 0,
    ]);
    expect($feed->refresh()->selected_period)->toBe('1h');
});

it('backfills a full NDAX daily batch through the shared repository without losing the first candle', function () {
    $this->travelTo('2026-12-15 00:00:00 UTC');
    config(['queue.default' => 'database', 'history_backfill.enabled' => true]);
    $oldest = strtotime('2026-08-15 UTC') * 1000;
    $start = strtotime('2026-07-16 UTC') * 1000;
    $feed = boundaryFeed($oldest, '1d', 'XRP/CAD');
    Bus::fake([BackfillMarketHistory::class, RebuildBackfilledIntelligence::class]);

    $client = Mockery::mock(ccxt\Exchange::class)->makePartial();
    $client->options = [];
    $client->shouldReceive('fetch_ohlcv')->once()->with('XRP/CAD', '1d', $start, 30, [
        'FromDate' => '2026-07-15 00:00:00', 'ToDate' => '2026-08-15 00:00:00',
    ])->andReturn(array_map(fn (int $at): array => [$at, 100, 102, 99, 101, 10],
        range($start, $oldest - 86400000, 86400000)));
    $tickers = new TickerRepository;
    $tickers->setExchange($client);
    $repository = Mockery::mock(ExchangeRepository::class)->makePartial();
    $repository->shouldReceive('setExchange')->once();
    $repository->shouldReceive('prepareCandleMarket')->once()->with('XRP/CAD');
    $repository->shouldReceive('periods')->once()->andReturn(['1d' => '1d']);
    $reflection = new ReflectionClass(ExchangeRepository::class);
    $reflection->getProperty('exchange')->setValue($repository, $feed->market->exchange);
    $reflection->getProperty('ccxtExchange')->setValue($repository, $client);
    $reflection->getProperty('tickerRepository')->setValue($repository, $tickers);
    $metadata = Mockery::mock(ExchangeMetadata::class);
    $metadata->shouldReceive('assertUsable')->once()->andReturn([]);

    boundaryClaim()->handle(app(MarketHistoryBackfill::class), $repository, app(TickerRepository::class),
        $metadata, app(BackfillIntelligence::class));

    $this->assertDatabaseCount('tickers', 31);
    $this->assertDatabaseHas('market_history_backfills', [
        'market_id' => $feed->market_id, 'status' => 'active', 'before_ms' => $start,
        'oldest_candle_ms' => $start, 'candles_received' => 30, 'history_revision' => 1,
        'empty_windows' => 0,
    ]);
    expect($feed->refresh()->selected_period)->toBe('1d');
});
