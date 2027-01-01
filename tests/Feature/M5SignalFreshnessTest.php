<?php

use App\Domain\Client\PaperDecisionService;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\SignalFreshness;
use App\Domain\Intelligence\SignalJournal;
use App\Models\ClientApiKey;
use App\Models\ClientMarketSetting;
use App\Models\Exchange;
use App\Models\Market;
use App\Models\MarketFeed;
use App\Models\MarketSignal;
use App\Models\MarketSubscription;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function f6Bearer(User $user): string
{
    $secret = 'tmk_'.str_repeat('f', 43);
    ClientApiKey::query()->create([
        'user_id' => $user->user_id, 'label' => 'f6', 'prefix' => substr($secret, 0, 12),
        'secret_hash' => hash('sha256', $secret),
    ]);

    return $secret;
}

function f6Market(User $user, string $period, int $decisionAtMs, string $referencePrice = '100', array $extraPayload = [],
    string $action = 'buy', string $reason = 'supported'): array
{
    $exchange = Exchange::query()->create(['name' => 'Kraken', 'class' => 'kraken', 'config' => '{}']);
    $market = Market::query()->create([
        'exchange_id' => $exchange->getKey(), 'symbol' => 'BTC/USD', 'tick_size' => '0.01',
    ]);
    MarketFeed::query()->create([
        'market_id' => $market->getKey(), 'selected_period' => $period, 'status' => 'active',
    ]);
    $subscription = MarketSubscription::query()->create([
        'user_id' => $user->getKey(), 'market_id' => $market->getKey(), 'active' => true,
    ]);
    ClientMarketSetting::query()->create([
        'user_id' => $user->getKey(), 'market_subscription_id' => $subscription->getKey(),
        'max_order_quote' => 100,
        'max_position_quote' => null, 'reserve_quote' => 0, 'max_spread_bps' => 50,
        'max_taker_fee_bps' => 50, 'max_signal_drift_bps' => 100, 'min_signal_confidence' => 0.6,
        'block_conflicting_exposure' => true, 'paper_initial_quote' => 1000,
        'alert_on_signal_change' => false, 'alert_on_execution_failure' => false, 'digest_frequency' => 'off',
    ]);

    $dataset = (string) Str::uuid();
    $model = (string) Str::uuid();
    $marketKey = ModelStore::marketKey('kraken', 'BTC/USD', $period);
    DB::table('research_datasets')->insert([
        'dataset_id' => $dataset, 'manifest' => '{}', 'created_at' => now(),
    ]);
    DB::table('intelligence_models')->insert([
        'model_id' => $model, 'dataset_id' => $dataset, 'market_key' => $marketKey,
        'status' => 'ready', 'generation_key' => null, 'sha256' => str_repeat('a', 64),
        'report' => '{}', 'created_at' => now(),
    ]);
    DB::table('intelligence_heads')->insert([
        'market_key' => $marketKey, 'model_id' => $model, 'updated_at' => now(),
    ]);
    $signal = MarketSignal::query()->create([
        'market_id' => $market->getKey(), 'snapshot_key' => hash('sha256', $model.$decisionAtMs),
        'period' => $period, 'model_id' => $model, 'decision_at_ms' => $decisionAtMs,
        'recorded_at_ms' => now()->getTimestampMs(), 'is_change' => true,
        'action' => $action, 'reason' => $reason,
        'payload' => ['confidence' => $reason === 'supported' ? 0.8 : 0.0, 'evidence_score' => 0.8,
            'reference_price' => $referencePrice, 'reference_price_source' => 'closed_candle_close', ...$extraPayload],
    ]);

    return [f6Bearer($user), $subscription, $signal];
}

it('publishes expiry and freshness even for stale coarse-period intelligence', function () {
    $this->freezeTime();
    config(['intelligence.max_signal_age_periods' => 2, 'intelligence.max_signal_age_seconds' => 86400]);
    [$secret, $subscription] = f6Market(User::factory()->create(), '1w', now()->subHours(25)->getTimestampMs());

    $response = $this->withToken($secret)->getJson('/api/v1/client/markets/'.$subscription->getKey())
        ->assertOk()->assertJsonPath('market.signal.is_fresh', false)
        ->assertJsonPath('market.signal.is_current_model', true)
        ->assertJsonPath('market.signal.action', 'buy');
    expect($response->json('market.signal.expires_at_ms'))->toBeLessThan(now()->getTimestampMs());
    expect($response->json('market.signal'))->not->toHaveKeys(['eligible', 'sizing', 'quote_balance', 'base_balance']);
});

it('explains a recorded expiry using the same effective limits as the live API', function (int $periods, int $seconds, int $lifetime) {
    $this->freezeTime();
    config(['intelligence.max_signal_age_periods' => $periods, 'intelligence.max_signal_age_seconds' => $seconds]);
    $decision = now()->subHour()->getTimestampMs();
    [$secret, $subscription, $signal] = f6Market(User::factory()->create(), '1d', $decision);
    $expected = $decision + $lifetime * 1000;

    $this->withToken($secret)->getJson('/api/v1/client/markets/'.$subscription->getKey())
        ->assertOk()->assertJsonPath('market.signal.expires_at_ms', $expected);

    $subscription->market->feed->update(['selected_period' => '4h']);
    $status = Artisan::call('trademinator:signal', [
        'exchange' => 'kraken', 'symbol' => 'BTC/USD', 'period' => 'auto', '--expiry-at' => (string) $decision,
    ]);
    expect($status)->toBe(0);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['selected_period_now'])->toBe('4h')
        ->and($report['max_signal_age_seconds'])->toBe($seconds)
        ->and($report['max_signal_age_periods'])->toBe($periods)
        ->and($report['observations'])->toHaveCount(1)
        ->and($report['observations'][0])->toMatchArray([
            'signal_id' => $signal->getKey(), 'model_id' => $signal->model_id, 'period' => '1d',
            'recalculated_expires_at_ms' => $expected, 'lifetime_seconds' => $lifetime,
            'default_expires_at_ms' => $decision + 86400000,
        ]);
    $this->assertDatabaseCount('market_signals', 1);
})->with([
    'default wall clock cap' => [2, 86400, 86400],
    'long clock alone still respects two candles' => [2, 2678400, 172800],
    'both windows allow 31 days' => [31, 2678400, 2678400],
]);

it('refuses raw inference, invalid timestamps and missing history during expiry inspection', function () {
    $this->freezeTime();
    $decision = now()->subHour()->getTimestampMs();
    f6Market(User::factory()->create(), '1d', $decision);
    $args = ['exchange' => 'kraken', 'symbol' => 'BTC/USD', 'period' => 'auto'];
    foreach ([['--raw' => true, '--expiry-at' => (string) $decision], ['--expiry-at' => 'bad'], ['--expiry-at' => (string) ($decision + 1)]] as $options) {
        expect(Artisan::call('trademinator:signal', $args + $options))->toBe(1);
    }
    $this->assertDatabaseCount('market_signals', 1);
});

it('exposes independent scoring without execution state', function () {
    $this->freezeTime();
    $scoring = ['version' => 'outcome-action-matrix-v2', 'decision_mode' => 'full',
        'action' => ['action' => 'buy', 'reason' => 'supported'],
        'outcome' => ['outcome' => 'bull', 'reason' => 'supported']];
    [$secret, $subscription] = f6Market(User::factory()->create(), '1h',
        now()->subMinutes(30)->getTimestampMs(), extraPayload: ['scoring' => $scoring]);

    $this->withToken($secret)->getJson('/api/v1/client/markets/'.$subscription->getKey())
        ->assertOk()->assertJsonPath('market.signal.scoring', $scoring)
        ->assertJsonPath('market.signal.is_fresh', true)
        ->assertJsonPath('market.signal.is_current_model', true)
        ->assertJsonPath('market.signal.action_meaning', 'supported_buy_by_outcome_action_matrix');
});

it('preserves actionable degraded Action-only evidence, without server trade authorization', function () {
    $this->freezeTime();
    [$secret, $subscription, $signal] = f6Market(User::factory()->create(), '1h',
        now()->subMinutes(30)->getTimestampMs(),
        extraPayload: ['confidence' => 0.82], action: 'buy', reason: 'degraded_action_only');
    DB::table('intelligence_models')->where('model_id', $signal->model_id)->update(['status' => 'abstaining']);
    $response = $this->withToken($secret)->getJson('/api/v1/client/markets/'.$subscription->getKey())
        ->assertOk()->assertJsonPath('market.signal.action', 'buy')
        ->assertJsonPath('market.signal.evidence_status', 'degraded')
        ->assertJsonPath('market.signal.confidence', 0.82)
        ->assertJsonPath('market.signal.is_current_model', true);
    expect($response->json('market.signal'))->not->toHaveKeys(['eligible', 'sizing']);
});

it('distinguishes abstaining evidence from supported HOLD', function () {
    $this->freezeTime();
    [$secret, $subscription] = f6Market(User::factory()->create(), '1h',
        now()->subMinutes(30)->getTimestampMs(),
        action: 'hodl', reason: 'insufficient_effective_neighbors');
    $this->withToken($secret)->getJson('/api/v1/client/markets/'.$subscription->getKey())
        ->assertOk()->assertJsonPath('market.signal.action', 'hold')
        ->assertJsonPath('market.signal.evidence_status', 'abstaining')
        ->assertJsonPath('market.signal.reason', 'insufficient_effective_neighbors');
});

it('reports a superseded model and changed candle period without rewriting the signal', function () {
    $this->freezeTime();
    [$secret, $subscription, $signal] = f6Market(User::factory()->create(), '1h',
        now()->subMinutes(30)->getTimestampMs());
    DB::table('intelligence_heads')->where('model_id', $signal->model_id)->delete();
    $this->withToken($secret)->getJson('/api/v1/client/markets/'.$subscription->getKey())
        ->assertOk()->assertJsonPath('market.signal.is_current_model', false);
    $subscription->market->feed->update(['selected_period' => '4h']);
    $this->withToken($secret)->getJson('/api/v1/client/markets/'.$subscription->getKey())
        ->assertOk()->assertJsonPath('market.signal.is_fresh', false)
        ->assertJsonPath('market.signal.is_current_model', false);
});

it('does not accept private balances on the retired decision route', function () {
    [$secret, $subscription] = f6Market(User::factory()->create(), '1h',
        now()->subMinutes(30)->getTimestampMs());
    $this->withToken($secret)->postJson('/api/v1/client/markets/'.$subscription->getKey().'/decision', [
        'quote_balance' => 500, 'base_balance' => 5,
    ])->assertNotFound();
});

it('uses a published two-day deadline across the API, paper decisions and diagnostics without retiring the model', function (): void {
    $this->freezeTime();
    config(['intelligence.adaptive_signal_expiry' => true, 'intelligence.max_signal_age_seconds' => 86400]);
    $decision = now()->subHours(25)->getTimestampMs();
    $expiry = $decision + 172_800_000;
    $policy = ['basis' => 'two_candles', 'expires_at_ms' => $expiry];
    [$secret, $subscription, $signal] = f6Market(User::factory()->create(), '1d', $decision,
        extraPayload: ['signal_expiry' => $policy], action: 'hodl');
    expect(app(SignalFreshness::class)->featureDeadline($decision, '1d'))->toBe($expiry);
    $url = '/api/v1/client/markets/'.$subscription->getKey();
    $this->withToken($secret)->getJson($url)->assertOk()->assertJsonPath('market.signal.is_fresh', true)
        ->assertJsonPath('market.signal.expires_at_ms', $expiry);
    $paper = app(PaperDecisionService::class);
    expect($paper->evaluate($subscription, [])['reason'])->toBe('server_hold');
    expect(Artisan::call('trademinator:signal', ['exchange' => 'kraken', 'symbol' => 'BTC/USD',
        'period' => 'auto', '--expiry-at' => (string) $decision]))->toBe(0);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['observations'][0])->toMatchArray(['signal_expiry' => $policy,
        'recalculated_expires_at_ms' => $expiry, 'default_expires_at_ms' => $decision + 86_400_000]);
    $this->travel(23)->hours();
    expect($paper->evaluate($subscription, [])['reason'])->toBe('stale_signal');
    $this->withToken($secret)->getJson($url)->assertOk()->assertJsonPath('market.signal.is_fresh', false)
        ->assertJsonPath('market.signal.is_current_model', true);
    $this->assertDatabaseHas('intelligence_heads', ['model_id' => $signal->model_id]);
});

it('preserves the first deadline on a changed observation for the same candle', function (): void {
    $this->freezeTime();
    config(['intelligence.adaptive_signal_expiry' => false, 'signal_memory.enabled' => false]);
    $decision = now()->subSeconds(10)->getTimestampMs();
    $policy = ['basis' => 'market', 'expires_at_ms' => $decision + 65_000];
    [, $subscription, $original] = f6Market(User::factory()->create(), '1m', $decision,
        extraPayload: ['signal_expiry' => $policy]);
    DB::table('intelligence_heads')->where('model_id', $original->model_id)->delete();
    $this->travel(1)->second();
    $revision = app(SignalJournal::class)->record($subscription->market, $decision);
    expect($revision->getKey())->not->toBe($original->getKey())
        ->and($revision->payload['publication_origin'])->toBe('revision')
        ->and($revision->payload['signal_expiry'])->toEqual($policy);
    $this->assertDatabaseEmpty('signal_publication_samples');
});
