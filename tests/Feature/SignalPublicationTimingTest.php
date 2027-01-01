<?php

use App\Domain\Client\ClientSignalPayload;
use App\Domain\Commercial\CreditLedger;
use App\Domain\Commercial\MarketHours;
use App\Domain\Commercial\MarketReadiness;
use App\Domain\Features\FeatureEngine;
use App\Domain\Intelligence\InitialMarketTraining;
use App\Domain\Intelligence\ProductionTargetSelector;
use App\Domain\Intelligence\SignalFreshness;
use App\Domain\Intelligence\SignalJournal;
use App\Domain\Intelligence\SignalPublicationTiming;
use App\Domain\MarketData\HistoryChanges;
use App\Jobs\TrainMarketIntelligence;
use App\Models\Market;
use App\Models\MarketFeed;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/MarketHoursFixtures.php';

beforeEach(function (): void {
    $this->travelTo('2027-01-01 00:00:00 UTC');
    config(['intelligence.adaptive_signal_expiry' => true, 'signal_memory.enabled' => false]);
    $this->timing = app(SignalPublicationTiming::class);
    $this->customer = User::factory()->create();
    $this->subscription = marketHoursSubscription($this->customer, assumeReady: false);
    $this->market = $this->subscription->market;
    $this->close = now()->getTimestampMs();
});

function publicationSamples(Market $market, int $close, int $count, int $delay, string $period = '1m'): void
{
    $rows = [];
    for ($i = 1; $i <= $count; $i++) {
        $rows[] = ['market_id' => $market->getKey(), 'period' => $period,
            'decision_at_ms' => $close - $i * 60_000, 'delay_ms' => $delay];
    }
    DB::table('signal_publication_samples')->insert($rows);
}

function publicationFeature(Market $market, int $close): void
{
    DB::table('market_features')->insert([
        'feature_id' => (string) Str::uuid7(), 'exchange' => $market->exchange->class,
        'symbol' => $market->symbol, 'period' => '1m', 'microtimestamp' => $close - 60_000,
        'available_at_ms' => $close, 'version' => FeatureEngine::VERSION, 'payload' => '{}',
    ]);
}

it('graduates at 100 per scope and shares the market sample across customers', function (): void {
    $other = marketHoursSubscription($this->customer, 'XRP/USD', 'kraken', false)->market;
    $peer = marketHoursSubscription($this->customer, 'BTC/USD', assumeReady: false)->market;
    $policy = fn () => $this->timing->policy($this->market, '1m', $this->close);
    publicationSamples($other, $this->close, 99, 10_001);
    publicationSamples($other, $this->close, 100, 1, '5m');
    expect($policy())->toMatchArray(['basis' => 'two_candles', 'observations' => 99,
        'expires_at_ms' => $this->close + 120_000]);
    publicationSamples($peer, $this->close, 1, 90_000);
    expect($policy())->toMatchArray(['basis' => 'global', 'observations' => 100, 'p99_ms' => 10_001,
        'allowance_ms' => 12_000, 'expires_at_ms' => $this->close + 72_000]);
    publicationSamples($peer, $this->close - 60_000, 99, 9_000);
    expect($policy())->toMatchArray(['basis' => 'exchange', 'observations' => 100, 'p99_ms' => 9_000]);
    publicationSamples($this->market, $this->close, 100, 5_000);
    $second = marketHoursSubscription(User::factory()->create(), assumeReady: false);
    expect($this->timing->policy($second->market, '1m', $this->close))
        ->toMatchArray(['basis' => 'market', 'observations' => 100, 'allowance_ms' => 6_000]);
});

it('bounds grace between one second and an additional candle', function (int $delay, int $expected): void {
    publicationSamples($this->market, $this->close, 100, $delay);
    expect($this->timing->policy($this->market, '1m', $this->close)['allowance_ms'])->toBe($expected);
})->with([[0, 1000], [10_000, 11_000], [59_000, 60_000], [600_000, 60_000]]);

it('uses actual UTC candle boundaries without a day cap and keeps periods distinct', function (): void {
    publicationSamples($this->market, $this->close, 100, 100);
    expect($this->timing->policy($this->market, '1d', $this->close)['expires_at_ms'])
        ->toBe(now()->addDays(2)->getTimestampMs())
        ->and($this->timing->policy($this->market, '1M', $this->close)['expires_at_ms'])
        ->toBe(now()->addMonths(2)->getTimestampMs());
});

it('ignores old, same-close and future data and prunes only expired samples', function (): void {
    publicationSamples($this->market, $this->close, 99, 5_000);
    publicationSamples($this->market, $this->close + 120_000, 2, 1);
    publicationSamples($this->market, now()->subDays(120)->getTimestampMs(), 1, 10_000);
    expect($this->timing->policy($this->market, '1m', $this->close)['observations'])->toBe(99);
    $this->timing->prune();
    $this->assertDatabaseCount('signal_publication_samples', 101);
});

it('records first live publication including abstentions, never catch-up, revisions or repairs', function (): void {
    MarketFeed::query()->create(['market_id' => $this->market->getKey(), 'selected_period' => '1m', 'status' => 'ready']);
    $journal = app(SignalJournal::class);
    $this->travel(65)->seconds();
    publicationFeature($this->market, $this->close + 60_000);
    $journal->recordPending($this->market);
    $first = $this->market->latestSignal()->first();
    expect($first->payload['publication_origin'])->toBe('live')
        ->and($first->payload['signal_expiry']['basis'])->toBe('two_candles')
        ->and($first->reason)->toBe('no_model');
    $this->assertDatabaseHas('signal_publication_samples', ['delay_ms' => 5_000]);
    $journal->recordPending($this->market);
    $this->timing->observe($first);
    $this->assertDatabaseCount('signal_publication_samples', 1);
    $this->travel(2)->minutes();
    publicationFeature($this->market, $this->close + 120_000);
    publicationFeature($this->market, $this->close + 180_000);
    $journal->recordPending($this->market);
    $this->assertDatabaseCount('signal_publication_samples', 2);
    $this->assertDatabaseMissing('signal_publication_samples', ['decision_at_ms' => $this->close + 120_000]);
    $this->travel(1)->minute();
    $open = $this->close + 180_000;
    app(HistoryChanges::class)->record($this->market->getKey(), '1m', $open, $open, 'kraken_archive');
    publicationFeature($this->market, $open + 60_000);
    $journal->recordPending($this->market);
    expect($this->market->latestSignal()->first()->payload['publication_origin'])->toBe('history_change');
    $this->assertDatabaseCount('signal_publication_samples', 2);
});

it('keeps operational delays and excludes manual replays and pre-subscription candles', function (): void {
    MarketFeed::query()->create(['market_id' => $this->market->getKey(), 'selected_period' => '1m', 'status' => 'ready']);
    $this->travel(10)->minutes();
    $journal = app(SignalJournal::class);
    publicationFeature($this->market, $this->close - 60_000);
    $journal->recordPending($this->market);
    expect($this->market->latestSignal()->first()->payload['publication_origin'])->toBe('initial_history');
    expect($journal->record($this->market, $this->close)->payload['publication_origin'])->toBe('replay');
    publicationFeature($this->market, $this->close + 60_000);
    $journal->recordPending($this->market);
    $this->assertDatabaseCount('signal_publication_samples', 1);
    $this->assertDatabaseHas('signal_publication_samples', ['delay_ms' => 540_000]);
});

it('learns while disabled, pins new deadlines and expires at the exact boundary', function (): void {
    MarketFeed::query()->create(['market_id' => $this->market->getKey(), 'selected_period' => '1m', 'status' => 'ready']);
    config(['intelligence.adaptive_signal_expiry' => false]);
    $journal = app(SignalJournal::class);
    publicationSamples($this->market, $this->close, 99, 10_000);
    publicationFeature($this->market, $this->close);
    $this->travel(5)->seconds();
    $journal->recordPending($this->market);
    $legacy = $this->market->latestSignal()->first();
    expect(app(SignalFreshness::class)->forSignal($legacy))->toBe($this->close + 120_000);
    $this->assertDatabaseCount('signal_publication_samples', 100);
    config(['intelligence.adaptive_signal_expiry' => true]);
    $this->travel(1)->minute();
    publicationFeature($this->market, $this->close + 60_000);
    $journal->recordPending($this->market);
    $api = app(ClientSignalPayload::class);
    $expiry = $this->close + 131_000;
    DB::table('signal_publication_samples')->delete();
    config(['intelligence.adaptive_signal_expiry' => false]);
    expect($api->for($this->subscription->fresh()))->toMatchArray(['expires_at_ms' => $expiry, 'is_fresh' => true]);
    $this->travel(66)->seconds();
    expect($api->for($this->subscription->fresh())['is_fresh'])->toBeFalse();
});

it('charges only after the first model is ready, without backdating or double billing', function (): void {
    $this->travel(5)->minutes();
    MarketFeed::query()->create(['market_id' => $this->market->getKey(), 'selected_period' => '1m', 'status' => 'ready']);
    marketHoursFund($this->customer, 2);
    $instance = (string) Str::uuid7();
    $hours = app(MarketHours::class);
    $snapshot = $hours->claim($this->customer, $this->subscription->getKey(), $instance);
    expect($snapshot['markets'][0])->toMatchArray(['preparing_intelligence' => true,
        'paid' => false, 'renewal_enabled' => false,
        'permissions' => ['intelligence' => false, 'paper_trading' => false, 'live_trading' => false]])
        ->and($hours->renew($this->customer))->toBe(0)
        ->and(app(CreditLedger::class)->balance($this->customer))->toBe(2);
    $this->assertDatabaseEmpty('commercial_market_terms');
    $this->travel(2)->hours();
    $this->mock(MarketReadiness::class)->shouldReceive('ready')->with($this->market->getKey())->andReturnTrue();
    $snapshot = $hours->claim($this->customer, $this->subscription->getKey(), $instance);
    expect($snapshot['markets'][0])->toMatchArray(['preparing_intelligence' => false, 'paid' => true,
        'paid_until' => '2027-01-01T04:00:00Z'])
        ->and($hours->renew($this->customer))->toBe(0)
        ->and(app(CreditLedger::class)->balance($this->customer))->toBe(1);
    $this->assertDatabaseCount('commercial_market_terms', 1);
});

it('does not reserve the last credit for a higher priority market in preparation', function (): void {
    $ready = marketHoursSubscription($this->customer, 'ETH/USD', assumeReady: false);
    $this->mock(MarketReadiness::class)->shouldReceive('ready')->andReturnUsing(fn (string $id) => $id === $ready->market_id);
    $instance = (string) Str::uuid7();
    $hours = app(MarketHours::class);
    $hours->claim($this->customer, $this->subscription->getKey(), $instance);
    $hours->claim($this->customer, $ready->getKey(), $instance);
    marketHoursFund($this->customer, 1);
    expect($hours->renew($this->customer))->toBe(1);
    $rows = collect($hours->snapshot($this->customer, $instance)['markets'])->keyBy('subscription_id');
    expect($rows[$ready->getKey()]['paid'])->toBeTrue()
        ->and($rows[$this->subscription->getKey()]['paid'])->toBeFalse();
});

it('suspends permissions and renewals on unavailable markets without deleting evidence', function (string $status): void {
    $feed = MarketFeed::query()->create(['market_id' => $this->market->getKey(), 'selected_period' => '1m', 'status' => 'ready']);
    $this->mock(MarketReadiness::class)->shouldReceive('ready')->andReturnTrue();
    marketHoursFund($this->customer, 2);
    $hours = app(MarketHours::class);
    $instance = (string) Str::uuid7();
    $hours->claim($this->customer, $this->subscription->getKey(), $instance);
    publicationFeature($this->market, $this->close);
    app(SignalJournal::class)->recordPending($this->market);
    $feed->update(['status' => $status]);
    $row = $hours->snapshot($this->customer, $instance)['markets'][0];
    expect($row['permissions']['paper_trading'])->toBeFalse()
        ->and($row['renewal_enabled'])->toBeFalse()
        ->and(app(ClientSignalPayload::class)->for($this->subscription->fresh())['is_fresh'])->toBeFalse();
    $this->travel(1)->hour();
    $hours->heartbeat($this->customer, $instance);
    $this->assertDatabaseCount('commercial_market_terms', 1);
    $this->assertDatabaseCount('market_signals', 1);
})->with(['delisted', 'blocked', 'error']);

it('starts one validated training run for shared pending demand once closed features reach the learner minimum', function (): void {
    config(['queue.default' => 'database', 'intelligence.enabled' => true]);
    Queue::fake([TrainMarketIntelligence::class]);
    $market = $this->market;
    MarketFeed::query()->create(['market_id' => $market->getKey(), 'selected_period' => '1m', 'status' => 'ready']);
    $this->subscription->update(['active' => false]);
    $start = fn () => app(InitialMarketTraining::class)->dispatch('bitso', 'XRP/USD', '1m');
    $minimum = app(ProductionTargetSelector::class)->forTraining()->action->minimumRows((int) config('intelligence.horizon'));
    for ($i = 1; $i < $minimum; $i++) {
        publicationFeature($market, $this->close - $i * 60_000);
    }
    $start();
    Queue::assertNothingPushed();
    DB::table('commercial_reservations')->insert(['id' => (string) Str::uuid7(), 'user_id' => $this->customer->getKey(),
        'target_market_id' => $market->getKey(), 'kind' => 'requested', 'created_at' => now(), 'updated_at' => now()]);
    publicationFeature($market, $this->close + 60_000);
    $start();
    Queue::assertNothingPushed();
    publicationFeature($market, $this->close);
    $start();
    marketHoursSubscription(User::factory()->create(), assumeReady: false);
    $start();
    Queue::assertPushed(TrainMarketIntelligence::class, 1);
    Queue::assertPushed(TrainMarketIntelligence::class, fn ($job) => $job->exchange === 'bitso' &&
        $job->symbol === 'XRP/USD' && $job->period === '1m' && $job->queue === config('intelligence.queue'));
});
