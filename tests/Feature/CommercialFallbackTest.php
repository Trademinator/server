<?php

use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\DocumentAcceptance;
use App\Domain\Commercial\MarketHours;
use App\Domain\Commercial\MarketReadiness;
use App\Models\MarketFeed;
use App\Models\User;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/MarketHoursFixtures.php';

function fallbackKey(User $user): string
{
    $key = 'tmk_'.Str::random(43);
    $user->clientApiKeys()->create(['label' => 'COM3', 'prefix' => substr($key, 0, 12), 'secret_hash' => hash('sha256', $key)]);

    return $key;
}

beforeEach(function (): void {
    config(['client.enabled' => true]);
    $this->travelTo('2026-12-16 10:30:00 UTC');
    $this->mock(MarketReadiness::class)->shouldReceive('ready')->andReturnTrue();
});

it('shares the rolling free fallback cooldown between the web and Client API', function (): void {
    $user = User::factory()->create();
    $first = marketHoursSubscription($user);
    $second = marketHoursSubscription($user, 'BTC/USD');
    $key = fallbackKey($user);
    $this->withToken($key)->putJson('/api/v1/client/commercial/fallback', ['market_id' => $first->market_id])
        ->assertOk()->assertJsonPath('saved', true)->assertJsonPath('meta.credits.balance', 0);
    $this->withToken($key)->putJson('/api/v1/client/commercial/fallback', ['market_id' => $first->market_id])->assertOk();
    $this->actingAs($user)->post(route('subscription.fallback'), ['market_id' => $second->market_id])->assertSessionHasErrors('subscription');
    $this->travelTo('2026-12-17 10:29:59 UTC');
    $this->withToken($key)->putJson('/api/v1/client/commercial/fallback', ['market_id' => $second->market_id])
        ->assertUnprocessable()->assertJsonValidationErrors('market_id');
    $this->travelTo('2026-12-17 10:30:00 UTC');
    $this->withToken($key)->putJson('/api/v1/client/commercial/fallback', ['market_id' => $second->market_id])->assertOk();
    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $user->getKey(), 'fallback_market_id' => $second->market_id]);
});

it('allows funded changes immediately and preserves the last selection time after exhaustion', function (): void {
    $user = User::factory()->create();
    $first = marketHoursSubscription($user);
    $second = marketHoursSubscription($user, 'BTC/USD');
    $accounts = app(CommercialAccounts::class);
    $accounts->setFallback($user, $first->market_id);
    marketHoursFund($user, 1);
    $accounts->setFallback($user, $second->market_id);
    app(MarketHours::class)->claim($user, $second->getKey(), (string) Str::uuid7());
    $this->withToken(fallbackKey($user))->putJson('/api/v1/client/commercial/fallback', ['market_id' => $first->market_id])
        ->assertUnprocessable()->assertJsonPath('meta.credits.balance', 0);
});

it('allows immediate replacement after permanent delisting', function (): void {
    $user = User::factory()->create();
    $first = marketHoursSubscription($user);
    $second = marketHoursSubscription($user, 'BTC/USD');
    app(CommercialAccounts::class)->setFallback($user, $first->market_id);
    MarketFeed::query()->create(['market_id' => $first->market_id, 'status' => 'delisted']);
    $this->withToken(fallbackKey($user))->putJson('/api/v1/client/commercial/fallback', ['market_id' => $second->market_id])->assertOk();
    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $user->getKey(), 'fallback_market_id' => $second->market_id]);
});

it('rejects unauthenticated clearing foreign and inactive fallback selections', function (): void {
    $user = User::factory()->create();
    $first = marketHoursSubscription($user);
    $foreign = marketHoursSubscription(User::factory()->create(), 'BTC/USD');
    $inactive = marketHoursSubscription($user, 'ETH/USD');
    $inactive->update(['active' => false]);
    $this->putJson('/api/v1/client/commercial/fallback', ['market_id' => $first->market_id])->assertUnauthorized();
    $key = fallbackKey($user);
    foreach ([null, $foreign->market_id, $inactive->market_id] as $id) {
        $this->withToken($key)->putJson('/api/v1/client/commercial/fallback', ['market_id' => $id])->assertUnprocessable();
    }
    $this->assertDatabaseEmpty('commercial_events');
});

it('keeps subscriptions discoverable at exhaustion while restricting intelligence to the explicit fallback', function (): void {
    $user = User::factory()->create();
    $first = marketHoursSubscription($user);
    $second = marketHoursSubscription($user, 'BTC/USD');
    app(CommercialAccounts::class)->setFallback($user, $first->market_id);
    $instance = (string) Str::uuid7();
    $hours = app(MarketHours::class);
    $hours->claim($user, $first->getKey(), $instance);
    $hours->claim($user, $second->getKey(), $instance);
    $key = fallbackKey($user);
    $this->withToken($key)->withHeader('X-Trademinator-Instance', $instance)
        ->getJson('/api/v1/client/markets')->assertOk()->assertJsonPath('markets.0.active', true)->assertJsonPath('markets.1.active', true);
    $this->getJson('/api/v1/client/commercial?instance_id='.$instance)->assertOk()
        ->assertJsonPath('ever_funded', false)->assertJsonPath('fallback_market_id', $first->market_id)
        ->assertJsonPath('markets.0.permissions.live_trading', false)->assertJsonPath('markets.0.permissions.paper_trading', true)
        ->assertJsonPath('markets.1.permissions.paper_trading', false);
    $this->getJson('/api/v1/client/markets/'.$second->getKey())->assertForbidden()->assertJsonMissingPath('market');
    $this->actingAs($user)->post(route('settings.disclosures'), ['accept' => collect(DocumentAcceptance::DOCUMENTS)->map(fn ($body) => hash('sha256', $body))->all()])->assertSessionHasNoErrors();
    marketHoursFund($user, 2);
    $this->postJson('/api/v1/client/commercial/heartbeat', ['instance_id' => $instance])->assertOk()
        ->assertJsonPath('ever_funded', true)->assertJsonPath('markets.0.permissions.live_trading', true)
        ->assertJsonPath('markets.1.permissions.live_trading', true)->assertJsonPath('meta.credits.balance', 0);
});

it('saves renewal priorities from the web and exposes the same ordering to the Client', function (): void {
    $user = User::factory()->create();
    $first = marketHoursSubscription($user);
    $second = marketHoursSubscription($user, 'BTC/USD');
    $instance = (string) Str::uuid7();
    $hours = app(MarketHours::class);
    $id = $hours->claim($user, $first->getKey(), $instance)['markets'][0]['id'];
    $rows = $hours->claim($user, $second->getKey(), $instance)['markets'];
    $secondId = collect($rows)->firstWhere('subscription_id', $second->getKey())['id'];
    $this->actingAs($user)->post(route('subscription.priority'), ['ranks' => [$id => 2, $secondId => 1]])
        ->assertRedirectToRoute('subscription.index');
    $this->assertDatabaseHas('commercial_market_access', ['id' => $secondId, 'priority' => 0]);
    $readiness = $this->mock(MarketReadiness::class);
    $readiness->shouldReceive('choices')->andReturn([$first->market_id => 'Ready']);
    $readiness->shouldReceive('ready')->andReturnTrue();
    $this->get(route('subscription.index'))->assertOk()
        ->assertSeeInOrder(['value="'.$secondId.'"', 'value="'.$id.'"'], false)
        ->assertSee('draggable="true"', false)->assertSee('name="market_id"', false);
    $this->withToken(fallbackKey($user))->getJson('/api/v1/client/commercial?instance_id='.$instance)
        ->assertOk()->assertJsonPath('markets.0.id', $secondId);
    $this->post(route('subscription.priority'), ['ranks' => [$id => 1, $secondId => 1]])->assertSessionHasErrors('ranks');
    $this->assertDatabaseHas('commercial_market_access', ['id' => $secondId, 'priority' => 0]);
});

it('pins the starred market and preserves the relative order through web and Client changes', function (): void {
    $user = User::factory()->create();
    $hours = app(MarketHours::class);
    $instance = (string) Str::uuid7();
    $ids = $choices = [];
    foreach (['XRP/USD', 'BTC/USD', 'ETH/USD', 'SOL/USD'] as $symbol) {
        $sub = marketHoursSubscription($user, $symbol);
        $choices[$sub->market_id] = $symbol;
        $rows = $hours->claim($user, $sub->getKey(), $instance)['markets'];
        $ids[] = collect($rows)->firstWhere('symbol', $symbol)['id'];
    }
    marketHoursFund($user, 10);
    [$a, $b, $c, $d] = $ids;
    $markets = array_keys($choices);
    $this->actingAs($user)->post(route('subscription.fallback'), [
        'market_id' => $markets[2], 'order' => [$b, $d, $c, $a],
    ])->assertSessionHasNoErrors();
    expect($hours->renewalOrder($user)->pluck('id')->all())->toBe([$c, $b, $d, $a]);
    $this->mock(MarketReadiness::class, function ($mock) use ($choices): void {
        $mock->shouldReceive('choices')->andReturn($choices);
        $mock->shouldReceive('ready')->andReturnTrue();
    });
    $this->get(route('subscription.index'))->assertOk()
        ->assertSeeInOrder(['data-pinned', $c, '★', $b, $d, $a], false);
    $this->post(route('subscription.priority'), ['order' => [$a, $d, $b, $c]])->assertSessionHasNoErrors();
    expect($hours->renewalOrder($user)->pluck('id')->all())->toBe([$c, $a, $d, $b]);
    $this->withToken(fallbackKey($user))->putJson('/api/v1/client/commercial/fallback', ['market_id' => $markets[3]])->assertOk();
    expect($hours->renewalOrder($user)->pluck('id')->all())->toBe([$d, $c, $a, $b]);
});
