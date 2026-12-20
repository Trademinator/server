<?php

use App\Domain\Commercial\CreditLedger;
use App\Domain\Commercial\MarketHours;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/MarketHoursFixtures.php';

function marketHoursApiKey(User $user): string
{
    $key = 'tmk_'.Str::random(43);
    $user->clientApiKeys()->create(['label' => 'COM2', 'prefix' => substr($key, 0, 12), 'secret_hash' => hash('sha256', $key)]);

    return $key;
}

beforeEach(function (): void {
    config(['client.enabled' => true]);
});

it('returns 401 without a bearer key and does not create billing state for browser authentication', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->postJson('/api/v1/client/commercial/heartbeat', ['instance_id' => (string) Str::uuid7()])
        ->assertUnauthorized()->assertJsonMissingPath('meta.credits');

    $this->assertDatabaseEmpty('commercial_client_instances');
    $this->assertDatabaseEmpty('commercial_market_access');
});

it('claims and resumes a market through the authenticated API with balance-only metadata', function (): void {
    $this->travelTo('2026-12-16 10:30:00 UTC');
    $user = User::factory()->create();
    $sub = marketHoursSubscription($user);
    marketHoursFund($user, 2);
    $instance = (string) Str::uuid7();
    $key = marketHoursApiKey($user);
    $url = '/api/v1/client/commercial/markets/'.$sub->getKey().'/claim';

    $first = $this->withToken($key)->postJson($url, ['instance_id' => $instance, 'credits' => 1000, 'user_id' => (string) Str::uuid7()]);
    $repeat = $this->withToken($key)->postJson($url, ['instance_id' => $instance]);

    foreach ([$first, $repeat] as $response) {
        $response->assertOk()->assertJsonPath('meta.credits', ['balance' => 1])
            ->assertJsonPath('markets.0.paid_until', '2026-12-16T12:00:00Z')
            ->assertJsonPath('heartbeat_seconds', 900)->assertJsonPath('offline_grace_seconds', 3600)
            ->assertHeader('Cache-Control', 'no-store, private')->assertDontSee($key);
    }
    $this->assertDatabaseCount('commercial_market_terms', 1);
});

it('returns 409 with a clear ownership conflict and balance without another debit', function (): void {
    $user = User::factory()->create();
    $sub = marketHoursSubscription($user);
    marketHoursFund($user, 3);
    app(MarketHours::class)->claim($user, $sub->getKey(), (string) Str::uuid7());

    $this->withToken(marketHoursApiKey($user))->postJson('/api/v1/client/commercial/markets/'.$sub->getKey().'/claim', ['instance_id' => (string) Str::uuid7()])
        ->assertConflict()->assertJsonPath('error.code', 'MARKET_ALREADY_IN_USE')->assertJsonPath('meta.credits.balance', 2)
        ->assertJsonPath('error.message', 'This market is already controlled by another Client instance. Stop and release it there before claiming it here.');

    $this->assertDatabaseCount('commercial_market_terms', 1);
});

it('returns authenticated 404 and 422 errors with the key holders balance and no financial changes', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $foreign = marketHoursSubscription($other);
    marketHoursFund($user, 7);
    marketHoursFund($other, 20);
    $key = marketHoursApiKey($user);
    $instance = (string) Str::uuid7();

    $this->withToken($key)->postJson('/api/v1/client/commercial/markets/'.$foreign->getKey().'/claim', ['instance_id' => $instance])
        ->assertNotFound()->assertJsonPath('meta.credits', ['balance' => 7]);
    $this->withToken($key)->postJson('/api/v1/client/commercial/heartbeat', ['instance_id' => 'invalid'])
        ->assertUnprocessable()->assertJsonValidationErrors('instance_id')->assertJsonPath('meta.credits', ['balance' => 7]);
    $this->withToken($key)->postJson('/api/v1/client/commercial/heartbeat', ['instance_id' => $instance])
        ->assertNotFound()->assertJsonPath('meta.credits.balance', 7);

    $this->assertDatabaseEmpty('commercial_market_terms');
    $this->assertDatabaseEmpty('commercial_client_instances');
    expect(app(CreditLedger::class)->balance($other))->toBe(20);
});

it('includes the balance in authenticated rate limits', function (): void {
    $user = User::factory()->create();
    marketHoursFund($user, 4);
    $key = marketHoursApiKey($user);
    $this->withToken($key)->getJson('/api/v1/client/commercial?instance_id='.Str::uuid7())->assertOk();
    $limiter = 'client-api'.sha1($user->getAuthIdentifier());
    RateLimiter::increment($limiter, 60, 120);

    $this->withToken($key)->getJson('/api/v1/client/commercial?instance_id='.Str::uuid7())
        ->assertTooManyRequests()->assertJsonPath('meta.credits', ['balance' => 4]);
});

it('returns 403 for suspended and unverified accounts without refreshing commercial presence', function (bool $suspended): void {
    $this->travelTo('2026-12-16 10:00:00 UTC');
    $user = User::factory()->create();
    $sub = marketHoursSubscription($user);
    marketHoursFund($user, 2);
    $instance = (string) Str::uuid7();
    app(MarketHours::class)->claim($user, $sub->getKey(), $instance);
    $key = marketHoursApiKey($user);
    $user->forceFill($suspended ? ['suspended_at' => now()] : ['email_verified_at' => null])->save();
    $this->travelTo('2026-12-16 10:30:00 UTC');

    $this->withToken($key)->withHeader('X-Trademinator-Instance', $instance)
        ->postJson('/api/v1/client/commercial/heartbeat', ['instance_id' => $instance])
        ->assertForbidden()->assertJsonPath('meta.credits.balance', 1);

    $this->assertDatabaseHas('commercial_client_instances', ['instance_id' => $instance, 'last_seen_at' => '2026-12-16 10:00:00']);
})->with([true, false]);

it('refreshes daemon activity only for a registered instance and leaves browser reads out of presence', function (): void {
    $this->travelTo('2026-12-16 10:00:00 UTC');
    $user = User::factory()->create();
    $sub = marketHoursSubscription($user);
    marketHoursFund($user, 5);
    $instance = (string) Str::uuid7();
    $hours = app(MarketHours::class);
    $hours->claim($user, $sub->getKey(), $instance);
    $key = marketHoursApiKey($user);
    $this->travelTo('2026-12-16 10:45:00 UTC');
    $this->withToken($key)->getJson('/api/v1/client/commercial?instance_id='.$instance)->assertOk();
    $this->assertDatabaseHas('commercial_client_instances', ['instance_id' => $instance, 'last_seen_at' => '2026-12-16 10:00:00']);

    $this->withToken($key)->withHeader('X-Trademinator-Instance', $instance)->getJson('/api/v1/client/entitlements')->assertOk();

    $this->assertDatabaseHas('commercial_client_instances', ['instance_id' => $instance, 'last_seen_at' => '2026-12-16 10:45:00']);
    $this->travelTo('2026-12-16 11:00:00 UTC');
    $this->artisan('trademinator:commercial-renew-hours')->expectsOutput('Purchased 1 market hours. Failed 0 accounts.')->assertSuccessful();
    expect(app(CreditLedger::class)->balance($user))->toBe(3);
    $this->withHeader('X-Trademinator-Instance', (string) Str::uuid7())->getJson('/api/v1/client/entitlements')->assertOk();
    $this->assertDatabaseCount('commercial_client_instances', 1);
});

it('sets priority and shuts down with explicit outstanding-order retention', function (): void {
    $this->travelTo('2026-12-16 10:00:00 UTC');
    $user = User::factory()->create();
    $sub = marketHoursSubscription($user);
    marketHoursFund($user, 2);
    $instance = (string) Str::uuid7();
    $hours = app(MarketHours::class);
    $id = $hours->claim($user, $sub->getKey(), $instance)['markets'][0]['id'];
    $key = marketHoursApiKey($user);
    $this->withToken($key)->putJson('/api/v1/client/commercial/priority', ['market_ids' => [$id]])->assertOk();
    $this->assertDatabaseHas('commercial_market_access', ['id' => $id, 'priority' => 0]);
    $this->withToken($key)->postJson('/api/v1/client/commercial/shutdown', ['instance_id' => $instance])
        ->assertUnprocessable()->assertJsonValidationErrors('outstanding_market_ids');

    $this->withToken($key)->postJson('/api/v1/client/commercial/shutdown', ['instance_id' => $instance, 'outstanding_market_ids' => [$id]])
        ->assertOk()->assertJsonPath('markets.0.state', 'stopping')->assertJsonPath('markets.0.permissions.intelligence', false);
    $this->withToken($key)->putJson('/api/v1/client/commercial/markets/'.$id.'/state', [
        'instance_id' => $instance, 'state' => 'stopped', 'outstanding_orders' => false,
    ])->assertOk()->assertJsonPath('markets.0.owned_by_this_instance', false);

    $this->assertDatabaseHas('commercial_market_access', ['id' => $id, 'state' => 'stopped', 'instance_id' => null]);
    expect(app(CreditLedger::class)->balance($user))->toBe(1);
});

it('rejects foreign priorities and stop requests without changing either account', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $sub = marketHoursSubscription($other);
    $instance = (string) Str::uuid7();
    $id = app(MarketHours::class)->claim($other, $sub->getKey(), $instance)['markets'][0]['id'];
    $key = marketHoursApiKey($user);

    $this->withToken($key)->putJson('/api/v1/client/commercial/priority', ['market_ids' => [$id]])
        ->assertUnprocessable()->assertJsonValidationErrors('market_ids');
    $this->withToken($key)->putJson('/api/v1/client/commercial/markets/'.$id.'/state', [
        'instance_id' => $instance, 'state' => 'stopped', 'outstanding_orders' => false,
    ])->assertNotFound();

    $this->assertDatabaseHas('commercial_market_access', ['id' => $id, 'state' => 'active', 'instance_id' => $instance, 'priority' => null]);
});

it('keeps the current Client free of billing until it explicitly claims a market', function (): void {
    $user = User::factory()->create();
    marketHoursSubscription($user);
    marketHoursFund($user, 5);

    $this->withToken(marketHoursApiKey($user))->getJson('/api/v1/client/markets')->assertOk()->assertJsonPath('meta.credits.balance', 5);
    $this->artisan('trademinator:commercial-renew-hours')->expectsOutput('Purchased 0 market hours. Failed 0 accounts.')->assertSuccessful();

    $this->assertDatabaseEmpty('commercial_market_access');
    $this->assertDatabaseEmpty('commercial_market_terms');
});

it('returns an authenticated JSON error with credits when the Client omits the Accept header', function (): void {
    $user = User::factory()->create();
    marketHoursFund($user, 4);

    $this->withToken(marketHoursApiKey($user))->post('/api/v1/client/commercial/heartbeat', [])
        ->assertUnprocessable()->assertJsonValidationErrors('instance_id')->assertJsonPath('meta.credits', ['balance' => 4]);

    $this->assertDatabaseEmpty('commercial_market_terms');
});

it('reports ownership from the authenticated Trademinator Key and rechecks the registry', function (): void {
    $user = User::factory()->create();
    $key = marketHoursApiKey($user);
    $instance = (string) Str::uuid7();
    $subscription = marketHoursSubscription($user);
    app(MarketHours::class)->claim($user, $subscription->getKey(), $instance);
    $path = '/api/v1/client/commercial';
    config(['operations.owner_uuid' => $user->getKey(), 'operations.owner_uuids' => []]);

    $this->withToken($key)->getJson($path.'?instance_id='.$instance)
        ->assertOk()->assertJsonPath('owner', true)->assertDontSee($key);
    $this->withToken($key)->postJson($path.'/heartbeat', ['instance_id' => $instance])
        ->assertOk()->assertJsonPath('owner', true);
    config(['operations.owner_uuid' => null]);
    $this->withToken($key)->postJson($path.'/heartbeat', ['instance_id' => $instance, 'owner' => true])
        ->assertOk()->assertJsonPath('owner', false);
});
