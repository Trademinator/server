<?php

use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\MarketReadiness;
use App\Domain\Commercial\SubscriptionLifecycle;
use App\Domain\Intelligence\DashboardData;
use App\Domain\MarketData\MarketSubscriptionEntitlement;
use App\Models\Exchange;
use App\Models\Market;
use App\Models\MarketSubscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->freezeSecond();
    DB::table('commercial_settings')->update(['mode' => 'production']);
    $this->customer = User::factory()->create();
    $this->exchange = Exchange::query()->create(['name' => 'Bitso', 'class' => 'bitso', 'config' => '{}']);
    $this->token = 'tmk_'.Str::random(43);
    $this->customer->clientApiKeys()->create([
        'label' => 'access', 'prefix' => substr($this->token, 0, 12), 'secret_hash' => hash('sha256', $this->token),
    ]);
    $this->withToken($this->token);
    $this->mock(MarketReadiness::class, function ($mock): void {
        $mock->shouldReceive('ready')->andReturnTrue();
    });
    $this->watch = function (string $symbol): MarketSubscription {
        $market = Market::query()->create(['exchange_id' => $this->exchange->getKey(), 'symbol' => $symbol, 'tick_size' => '0.01']);

        return $this->customer->subscriptions()->create(['market_id' => $market->getKey(), 'active' => true]);
    };
});

it('retains only the selected fallback on the dashboard and Client before the expiry sweep', function (): void {
    $accounts = app(CommercialAccounts::class);
    app(SubscriptionLifecycle::class)->recordPayment($this->customer, 'test:expiry', $accounts->plan('basic')->id,
        'monthly', CarbonImmutable::now()->addMonth(), CarbonImmutable::now());
    $first = ($this->watch)('BTC/USD');
    $second = ($this->watch)('ETH/USD');
    $accounts->setFallback($this->customer, $second->market_id);
    $dashboard = app(DashboardData::class);
    expect($dashboard->subscriptions($this->customer)->count())->toBe(2);
    $this->travelTo($accounts->current($this->customer)->ends_at);
    expect($dashboard->subscriptions($this->customer)->pluck('market_id')->all())->toBe([$second->market_id]);
    $url = '/api/v1/client/markets/'.$first->getKey();
    $this->getJson($url)->assertForbidden()->assertJsonMissingPath('market');
    $this->getJson('/api/v1/client/markets/'.$second->getKey())->assertOk()->assertJsonPath('market.active', true);
    $items = collect($this->getJson('/api/v1/client/markets')->assertOk()->json('markets'))->keyBy('subscription_id');
    expect($items[$first->getKey()]['active'])->toBeFalse()->and($items[$second->getKey()]['active'])->toBeTrue();
    $this->getJson($url.'/reports')->assertOk();
    $this->actingAs($this->customer)->get(route('markets.intelligence', $first))->assertNotFound();
    $this->getJson(route('dashboard.chart', $first))->assertNotFound();
    expect($first->refresh()->active)->toBeTrue()->and($second->refresh()->active)->toBeTrue();
    $this->assertDatabaseCount('commercial_payments', 1);
});

it('preflights new subscriptions while preserving an existing subscription at capacity', function (): void {
    $policy = app(MarketSubscriptionEntitlement::class);
    ($this->watch)('BTC/USD');
    expect($policy->canSubscribe($this->customer, $this->exchange, 'BTC/USD'))->toBeTrue()
        ->and($policy->canSubscribe($this->customer, $this->exchange, 'ETH/USD'))->toBeFalse();
    $this->artisan('trademinator:market-subscription', [
        'action' => 'subscribe', 'user' => $this->customer->getKey(), 'exchange' => 'bitso',
        'symbol' => 'ETH/USD', '--tick-size' => '0.01',
    ])->expectsOutputToContain('This market is unavailable for your account. Check your subscription permissions.')->assertFailed();
    $this->assertDatabaseCount('market_subscriptions', 1);
    $this->customer->suspended_at = now();
    expect($policy->canSubscribe($this->customer, $this->exchange, 'BTC/USD'))->toBeFalse();
});

it('rejects current inference using another model market without removing access to history', function (): void {
    $watch = ($this->watch)('BTC/USD');
    $url = '/api/v1/client/markets/'.$watch->getKey().'/replay';
    $this->postJson($url.'/infer', [
        'source_exchange' => 'bitso', 'model_exchange' => 'kraken', 'period' => '1h', 'model_id' => (string) Str::uuid(),
        'family' => 'production', 'intelligence' => 'current', 'decision_at_ms' => now()->getTimestampMs(),
        'candles' => [[0, 1, 1, 1, 1, 0]],
    ])->assertForbidden();
    DB::table('commercial_settings')->delete();
    $this->getJson('/api/v1/client/markets')->assertStatus(503);
    $this->getJson($url.'/history?source_exchange=bitso&period=1h&from_ms=0&to_ms=3600000')->assertOk();
    expect($watch->refresh()->active)->toBeTrue();
});
