<?php

use App\Domain\Commercial\MarketReadiness;
use App\Domain\Features\FeatureEngine;
use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\ModelStore;
use App\Domain\MarketData\CandleGapRepairs;
use App\Domain\MarketData\ExchangeCredentials;
use App\Domain\MarketData\ExchangeMetadata;
use App\Domain\MarketData\MarketFeedDispatcher;
use App\Domain\MarketData\MarketHistoryBackfill;
use App\Domain\Research\FeatureSchema;
use App\Jobs\CollectMarketFeed;
use App\Jobs\RecordMarketSignal;
use App\Jobs\TrainMarketIntelligence;
use App\Models\ClientApiKey;
use App\Models\Exchange;
use App\Models\ExchangeCredential;
use App\Models\Market;
use App\Models\MarketFeed;
use App\Models\MarketSignal;
use App\Models\MarketSubscription;
use App\Models\User;
use App\Repositories\ExchangeRepository;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

function reservedCommercialMarket(User $user): Market
{
    $exchange = Exchange::query()->create(['name' => 'Kraken', 'class' => 'kraken', 'config' => '{}']);
    $market = Market::query()->create(['exchange_id' => $exchange->getKey(), 'symbol' => 'BTC/USD', 'tick_size' => '0.01']);
    MarketFeed::query()->create(['market_id' => $market->getKey(), 'selected_period' => '15m', 'status' => 'pending', 'next_pull_at' => now()]);
    MarketSubscription::query()->create(['market_id' => $market->getKey(), 'user_id' => $user->getKey(), 'active' => false]);
    DB::table('commercial_reservations')->insert([
        'id' => (string) Str::uuid7(), 'user_id' => $user->getKey(), 'target_market_id' => $market->getKey(),
        'kind' => 'requested', 'created_at' => now(), 'updated_at' => now(),
    ]);

    return $market;
}

it('collects the reserved market without activating the subscription and stops when cancelled', function (): void {
    $this->freezeTime();
    $market = reservedCommercialMarket(User::factory()->create());
    Bus::fake([CollectMarketFeed::class]);

    expect(app(MarketFeedDispatcher::class)->dispatchDue())->toBe(1);
    Bus::assertDispatched(CollectMarketFeed::class, fn ($job): bool => $job->marketId === $market->getKey());
    expect(app(MarketHistoryBackfill::class)->feeds()->pluck('market_id')->all())->toBe([$market->getKey()]);
    expect(app(CandleGapRepairs::class)->feeds()->pluck('market_id')->all())->toBe([$market->getKey()]);
    $this->assertDatabaseHas('market_subscriptions', ['market_id' => $market->getKey(), 'active' => false]);

    DB::table('commercial_reservations')->where('target_market_id', $market->getKey())->delete();
    $market->feed()->update(['lease_token' => null, 'lease_until' => null]);
    expect(app(MarketFeedDispatcher::class)->dispatchOne($market->getKey(), true))->toBeFalse();
    expect(app(MarketHistoryBackfill::class)->feeds()->exists())->toBeFalse();
});

it('starts onboarding only when a valid lease actually begins preparing a market', function (): void {
    $this->freezeTime();
    $user = User::factory()->create();
    $market = reservedCommercialMarket($user);
    $token = (string) Str::uuid7();
    $market->feed()->update(['selected_period' => null, 'lease_token' => $token, 'status' => 'queued']);
    DB::table('commercial_onboarding')->insert([
        'id' => (string) Str::uuid7(), 'user_id' => $user->getKey(), 'market_id' => $market->getKey(),
        'pending_market_id' => $market->getKey(), 'period_start' => now(), 'state' => 'reserved', 'created_at' => now(),
    ]);
    $this->mock(ExchangeMetadata::class)->shouldReceive('assertUsable')->once()->andReturn([]);
    $repository = $this->mock(ExchangeRepository::class);
    $repository->shouldReceive('setExchange')->once();
    $repository->shouldReceive('periods')->once()->andReturn([]);

    app()->call([new CollectMarketFeed($market->getKey(), (string) Str::uuid7()), 'handle']);
    $this->assertDatabaseHas('commercial_onboarding', ['state' => 'reserved', 'started_at' => null]);
    app()->call([new CollectMarketFeed($market->getKey(), $token), 'handle']);
    $this->assertDatabaseHas('commercial_onboarding', ['state' => 'started', 'started_at' => now()]);
    expect($market->feed->status)->toBe('pending');
});

it('prepares intelligence for pending demand without scheduling any live signals', function (): void {
    $this->freezeTime();
    config(['intelligence.enabled' => true, 'queue.default' => 'database', 'intelligence.signals.connection' => 'database', 'dashboard.signals_enabled' => true]);
    reservedCommercialMarket(User::factory()->create());
    Queue::fake([TrainMarketIntelligence::class, RecordMarketSignal::class]);

    $this->artisan('trademinator:dispatch-market-intelligence')->assertSuccessful();
    $this->artisan('trademinator:dispatch-market-signals')->assertSuccessful();

    Queue::assertPushed(TrainMarketIntelligence::class, fn ($job): bool => $job->exchange === 'kraken' && $job->symbol === 'BTC/USD' && $job->period === '15m');
    Queue::assertNotPushed(RecordMarketSignal::class);
});

it('requires an exact unsuspended reservation owner for feed demand and read-only exchange access', function (): void {
    $this->freezeTime();
    $user = User::factory()->create();
    $market = reservedCommercialMarket($user);
    $other = User::factory()->create();
    MarketSubscription::query()->create(['market_id' => $market->getKey(), 'user_id' => $other->getKey(), 'active' => false]);
    ExchangeCredential::factory()->create(['user_id' => $other->getKey(), 'exchange_id' => $market->exchange_id]);
    $keys = app(ExchangeCredentials::class);
    expect($keys->resolve($market->exchange, symbol: $market->symbol))->toBeNull();

    $credential = ExchangeCredential::factory()->create(['user_id' => $user->getKey(), 'exchange_id' => $market->exchange_id]);
    expect($keys->resolve($market->exchange, symbol: $market->symbol)?->getKey())->toBe($credential->getKey());
    expect($keys->resolve($market->exchange, symbol: 'ETH/USD'))->toBeNull();

    $user->forceFill(['suspended_at' => now()])->save();
    expect($keys->resolve($market->exchange, symbol: $market->symbol))->toBeNull();
    expect(app(MarketHistoryBackfill::class)->feeds()->exists())->toBeFalse();
    expect(app(MarketFeedDispatcher::class)->dispatchOne($market->getKey(), true))->toBeFalse();
});

it('retains a working published Action model for the selected period and verifies the artifact', function (): void {
    $this->freezeTime();
    $market = reservedCommercialMarket(User::factory()->create());
    $path = sys_get_temp_dir().'/commercial-readiness-'.Str::uuid7();
    config(['intelligence.path' => $path, 'intelligence.max_model_age_days' => 14]);
    $readiness = app(MarketReadiness::class);
    expect($readiness->ready($market->getKey()))->toBeFalse();

    $dataset = (string) Str::uuid7();
    $model = (string) Str::uuid7();
    $key = ModelStore::marketKey('kraken', 'BTC/USD', '15m');
    $report = [
        'feature_version' => FeatureEngine::VERSION, 'validation_version' => IntelligenceTrainer::VERSION,
        'rubix_ml_major' => \Rubix\ML\VERSION, 'trained_as_of_ms' => now()->getTimestampMs(),
        'keys' => FeatureSchema::keys('core'), 'training_data' => ['schema' => 'core'],
        'action' => ['status' => 'ready'], 'outcome' => ['status' => 'abstaining'],
    ];
    DB::table('research_datasets')->insert(['dataset_id' => $dataset, 'manifest' => '{}', 'created_at' => now()]);
    DB::table('intelligence_models')->insert([
        'model_id' => $model, 'dataset_id' => $dataset, 'market_key' => $key, 'status' => 'ready',
        'report' => json_encode($report, JSON_THROW_ON_ERROR), 'sha256' => hash('sha256', 'current model'), 'created_at' => now(),
    ]);
    DB::table('intelligence_heads')->insert(['market_key' => $key, 'model_id' => $model, 'updated_at' => now()]);
    expect($readiness->ready($market->getKey()))->toBeFalse();

    File::ensureDirectoryExists($path);
    try {
        $artifact = app(ModelStore::class)->path($model);
        File::put($artifact, 'corrupted');
        expect($readiness->ready($market->getKey()))->toBeFalse();
        File::put($artifact, 'current model');
        expect($readiness->ready($market->getKey()))->toBeTrue();
        expect($readiness->choices())->toHaveKey($market->getKey());
        $market->feed()->update(['selected_period' => '1h']);
        expect($readiness->ready($market->getKey()))->toBeFalse();
        $market->feed()->update(['selected_period' => '15m']);
        $this->travel(14)->days();
        expect($readiness->ready($market->getKey()))->toBeTrue();
    } finally {
        File::deleteDirectory($path);
    }
});

it('requires an explicit delisting to release a slot and keeps its feed idle', function (): void {
    $this->freezeTime();
    $market = reservedCommercialMarket(User::factory()->create());
    $market->feed()->update(['status' => 'error']);
    $readiness = app(MarketReadiness::class);
    expect($readiness->delisted($market->getKey()))->toBeFalse();

    $market->feed()->update(['status' => 'delisted']);
    expect($readiness->delisted($market->getKey()))->toBeTrue();
    expect(app(MarketFeedDispatcher::class)->dispatchOne($market->getKey(), true))->toBeFalse();
});

function commercialDemandToken(User $user): string
{
    $token = 'tmk_'.Str::random(43);
    ClientApiKey::query()->create([
        'user_id' => $user->getKey(), 'label' => 'reserved', 'prefix' => substr($token, 0, 12),
        'secret_hash' => hash('sha256', $token),
    ]);

    return $token;
}

it('hides pending signal identifiers and payloads per account while allowing protective reports', function (): void {
    $this->freezeTime();
    $user = User::factory()->create();
    $market = reservedCommercialMarket($user);
    $signal = MarketSignal::factory()->create(['market_id' => $market->getKey(), 'period' => '15m',
        'action' => 'buy', 'reason' => 'supported', 'decision_at_ms' => now()->subMinute()->getTimestampMs()]);
    $subscription = $market->subscriptions()->sole();
    $url = '/api/v1/client/markets/'.$subscription->getKey();
    $this->withToken(commercialDemandToken($user));
    $this->getJson('/api/v1/client/markets')->assertOk()->assertJsonPath('markets.0.active', false)
        ->assertJsonPath('markets.0.preparing_intelligence', true)
        ->assertJsonPath('markets.0.latest_signal_id', null);
    $this->getJson($url)->assertStatus(202)->assertJsonPath('code', 'MARKET_PENDING')
        ->assertJsonPath('reason', 'preparing_intelligence')->assertJsonMissingPath('market');
    $this->postJson($url.'/reports', [
        'signal_id' => $signal->getKey(), 'side' => 'sell', 'event' => 'fill',
        'quantity' => '1', 'price' => '50', 'occurred_at_ms' => now()->getTimestampMs(),
        'protective' => true, 'idempotency_key' => 'reserved-exit',
    ])->assertCreated();
    $this->getJson($url.'/reports')->assertOk()->assertJsonCount(1, 'reports');

    $other = User::factory()->create();
    $otherSubscription = $market->subscriptions()->create(['user_id' => $other->getKey(), 'active' => true]);
    $this->withToken(commercialDemandToken($other));
    $this->getJson($url)->assertNotFound();
    $this->getJson('/api/v1/client/markets')->assertOk()->assertJsonPath('markets.0.latest_signal_id', $signal->getKey());
    $this->getJson('/api/v1/client/markets/'.$otherSubscription->getKey())->assertOk()
        ->assertJsonPath('market.signal.id', $signal->getKey());
});

it('returns 409 when replay directly or indirectly selects the pending market', function (): void {
    $this->freezeTime();
    $user = User::factory()->create();
    $market = reservedCommercialMarket($user);
    $exchange = Exchange::query()->create(['name' => 'Bitso', 'class' => 'bitso', 'config' => '{}']);
    $other = Market::query()->create(['exchange_id' => $exchange->getKey(), 'symbol' => $market->symbol, 'tick_size' => '0.01']);
    $active = $other->subscriptions()->create(['user_id' => $user->getKey(), 'active' => true]);
    $reservedUrl = '/api/v1/client/markets/'.$market->subscriptions()->sole()->getKey().'/replay';
    $activeUrl = '/api/v1/client/markets/'.$active->getKey().'/replay';

    $this->withToken(commercialDemandToken($user));
    $this->getJson($reservedUrl.'/models?model_exchange=bitso&period=15m')->assertStatus(409);
    $this->getJson($activeUrl.'/models?model_exchange=kraken&period=15m')->assertStatus(409);
    $this->getJson($activeUrl.'/history?source_exchange=kraken&period=15m&from_ms=0&to_ms=900000')->assertStatus(409);
    $this->postJson($activeUrl.'/infer', [
        'source_exchange' => 'bitso', 'model_exchange' => 'kraken', 'period' => '15m',
        'family' => 'production', 'model_id' => (string) Str::uuid7(), 'intelligence' => 'historical',
        'decision_at_ms' => 900000, 'candles' => [[0, '100', '102', '99', '101', '10']],
    ])->assertStatus(409);
    $this->getJson($activeUrl.'/models?model_exchange=bitso&period=15m')->assertOk();
});
