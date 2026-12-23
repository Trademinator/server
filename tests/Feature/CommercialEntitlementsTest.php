<?php

use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\CommercialGrants;
use App\Domain\Commercial\DocumentAcceptance;
use App\Domain\Commercial\MarketSlots;
use App\Domain\Commercial\SubscriptionLifecycle;
use App\Models\Exchange;
use App\Models\Market;
use App\Models\MarketSubscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function commercialEntitlementKey(User $user): string
{
    $accept = collect(DocumentAcceptance::DOCUMENTS)->map(fn ($text) => hash('sha256', $text))->all();
    DocumentAcceptance::record(Request::create('/', 'POST', ['accept' => $accept]), $user, DocumentAcceptance::LIVE);
    $secret = 'tmk_'.Str::random(43);
    $user->clientApiKeys()->create([
        'label' => 'entitlements', 'prefix' => substr($secret, 0, 12), 'secret_hash' => hash('sha256', $secret),
    ]);

    return $secret;
}

function basicEntitlementCustomer(): User
{
    $user = User::factory()->create();
    app(SubscriptionLifecycle::class)->recordPayment($user, 'test:basic', app(CommercialAccounts::class)->plan('basic')->id,
        'annual', CarbonImmutable::parse('2027-01-31 12:00:00 UTC'), CarbonImmutable::now('UTC'));

    return $user;
}

beforeEach(function (): void {
    $this->travelTo('2026-01-31 12:00:00 UTC');
    config(['client.enabled' => true, 'human_training.enabled' => true, 'human_training.trainer_uuids' => []]);
    DB::table('commercial_settings')->update(['mode' => 'production']);
});

it('returns 401 without a Client key even for a signed-in owner', function (): void {
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->getKey()]);

    $this->actingAs($owner)->getJson('/api/v1/client/entitlements')->assertUnauthorized()->assertJsonMissingPath('permissions');
});

it('returns 403 for a suspended owner despite unrestricted commercial access', function (): void {
    $owner = User::factory()->create(['suspended_at' => now()]);
    config(['operations.owner_uuid' => $owner->getKey()]);

    $this->withToken(commercialEntitlementKey($owner))->getJson('/api/v1/client/entitlements')
        ->assertForbidden()->assertJsonPath('error.code', 'account_unavailable')->assertJsonMissingPath('permissions');
});

it('returns only Free access for the key holder and independent training permission without creating an account', function (): void {
    $paid = basicEntitlementCustomer();
    $user = User::factory()->create();
    config(['human_training.trainer_uuids' => [$user->getKey()]]);
    $key = commercialEntitlementKey($user);

    $response = $this->withToken($key)->getJson('/api/v1/client/entitlements?user_id='.$paid->getKey());

    $response->assertOk()->assertHeader('X-Trademinator-API-Version', '1')->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('api_version', 1)->assertJsonPath('mode', 'production')->assertJsonPath('unrestricted', false)
        ->assertJsonPath('plan', 'free')->assertJsonPath('status', 'active')->assertJsonPath('expires_at', null)
        ->assertJsonPath('market_slots.maximum', 1)->assertJsonPath('market_slots.used', 0)->assertJsonPath('market_slots.available', 1)
        ->assertJsonPath('onboarding.maximum', 0)->assertJsonPath('onboarding.remaining', 0)
        ->assertJsonPath('permissions.paper_trading', true)->assertJsonPath('permissions.live_trading', false)
        ->assertJsonPath('permissions.human_training', true)->assertJsonMissingPath('user_id')
        ->assertDontSee($key)->assertDontSee($user->email)->assertDontSee($paid->getKey());
    expect($response->json('checked_at'))->toMatch('/^2026-01-31T12:00:00(?:\.0+)?Z$/');
    $this->assertDatabaseMissing('commercial_accounts', ['user_id' => $user->getKey()]);
});

it('reports unlimited capacity independently of human training and Client authorization', function (string $mode, bool $owner): void {
    $user = User::factory()->create();
    DB::table('commercial_settings')->update(['mode' => $mode]);
    config(['operations.owner_uuid' => $owner ? $user->getKey() : null, 'human_training.enabled' => false]);

    $this->withToken(commercialEntitlementKey($user))->getJson('/api/v1/client/entitlements')
        ->assertOk()->assertJsonPath('mode', $mode)->assertJsonPath('unrestricted', true)
        ->assertJsonStructure(['market_slots' => ['maximum', 'available'], 'onboarding' => ['maximum', 'remaining']])
        ->assertJsonPath('market_slots.maximum', null)->assertJsonPath('market_slots.available', null)
        ->assertJsonPath('onboarding.maximum', null)->assertJsonPath('onboarding.remaining', null)
        ->assertJsonPath('permissions.paper_trading', true)->assertJsonPath('permissions.live_trading', true)
        ->assertJsonPath('permissions.human_training', false)->assertJsonMissingPath('permissions.live_authorized');
})->with(['Development customer' => ['development', false], 'Production owner' => ['production', true]]);

it('counts a pending replacement once and a separate reservation as another market under legacy limits', function (): void {
    $user = basicEntitlementCustomer();
    $exchange = Exchange::query()->create(['class' => 'kraken', 'name' => 'Kraken', 'config' => '{}']);
    $create = fn (string $symbol): Market => Market::query()->create([
        'exchange_id' => $exchange->getKey(), 'symbol' => $symbol, 'tick_size' => '0.01',
    ]);
    $current = $create('BTC/USD');
    MarketSubscription::query()->create(['market_id' => $current->getKey(), 'user_id' => $user->getKey(), 'active' => true]);
    $slots = app(MarketSlots::class);
    app(CommercialAccounts::class)->locked($user, function (object $account) use ($user, $slots, $create, $current): void {
        $slots->assign($user, $account, $create('ETH/USD'), $current->getKey());
        $slots->assign($user, $account, $create('XRP/USD'));
    });

    $response = $this->withToken(commercialEntitlementKey($user))->getJson('/api/v1/client/entitlements');

    $response->assertOk()->assertJsonPath('plan', 'basic')->assertJsonPath('status', 'active')
        ->assertJsonPath('market_slots.maximum', 3)->assertJsonPath('market_slots.used', 2)->assertJsonPath('market_slots.available', 1)
        ->assertJsonPath('onboarding.maximum', 3)->assertJsonPath('onboarding.used', 2)->assertJsonPath('onboarding.remaining', 1)
        ->assertJsonPath('onboarding.adjustment', 0)->assertJsonPath('permissions.live_trading', true)
        ->assertJsonPath('permissions.human_training', false)->assertDontSee('test:basic');
    expect($response->json('expires_at'))->toMatch('/^2027-01-31T12:00:00(?:\.0+)?Z$/');
    expect($response->json('onboarding.resets_at'))->toMatch('/^2026-02-28T12:00:00(?:\.0+)?Z$/');
    $this->assertDatabaseCount('commercial_reservations', 2);
});

it('ends live eligibility exactly at cancellation even with payment grace and before reconciliation', function (): void {
    DB::table('commercial_settings')->update(['grace_days' => 3]);
    $user = basicEntitlementCustomer();
    app(SubscriptionLifecycle::class)->cancel($user);
    $this->withToken(commercialEntitlementKey($user));
    $this->travelTo('2027-01-31 11:59:59 UTC');
    $this->getJson('/api/v1/client/entitlements')->assertOk()->assertJsonPath('status', 'cancelling')
        ->assertJsonPath('permissions.live_trading', true);

    $this->travelTo('2027-01-31 12:00:00 UTC');

    $this->getJson('/api/v1/client/entitlements')->assertOk()->assertJsonPath('plan', 'free')
        ->assertJsonPath('status', 'expired')->assertJsonPath('market_slots.maximum', 1)
        ->assertJsonPath('permissions.live_trading', false)->assertJsonPath('permissions.paper_trading', true);
    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $user->getKey(), 'type' => 'paid', 'status' => 'cancelling']);
});

it('applies a temporary custom grant and removes it at its UTC deadline without a billing change', function (): void {
    [$owner, $user] = User::factory()->count(2)->create();
    config(['operations.owner_uuid' => $owner->getKey()]);
    $end = CarbonImmutable::parse('2026-02-20 09:30:00 UTC');
    app(CommercialGrants::class)->issue($owner, $user, [
        'type' => 'extension', 'ends_at' => $end, 'market_slots' => 8, 'live_trading' => true, 'reason' => 'Private partner review',
    ]);
    $this->withToken(commercialEntitlementKey($user));
    $response = $this->getJson('/api/v1/client/entitlements');

    $response->assertOk()->assertJsonPath('plan', 'custom')->assertJsonPath('market_slots.maximum', 8)
        ->assertJsonPath('permissions.live_trading', true)->assertDontSee('Private partner review');
    expect($response->json('expires_at'))->toMatch('/^2026-02-20T09:30:00(?:\.0+)?Z$/');
    $this->travelTo($end);
    $this->getJson('/api/v1/client/entitlements')->assertOk()->assertJsonPath('plan', 'free')
        ->assertJsonPath('permissions.live_trading', false)->assertJsonPath('market_slots.maximum', 1);
    $this->assertDatabaseCount('commercial_payments', 0);
});

it('returns 503 without cached permissions or a downgrade when commercial settings become unavailable', function (): void {
    $user = basicEntitlementCustomer();
    $this->withToken(commercialEntitlementKey($user));
    $this->getJson('/api/v1/client/entitlements')->assertOk()->assertJsonPath('permissions.live_trading', true);
    DB::table('commercial_settings')->delete();

    $this->getJson('/api/v1/client/entitlements')->assertStatus(503)->assertJsonPath('error.code', 'entitlements_unavailable')
        ->assertJsonMissingPath('permissions')->assertJsonMissingPath('plan');
    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $user->getKey(), 'type' => 'paid', 'status' => 'active']);
});

it('refuses to grant live access for inconsistent paid terms without changing the subscription', function (): void {
    $user = basicEntitlementCustomer();
    DB::table('commercial_accounts')->where('user_id', $user->getKey())->update(['interval' => null]);

    $this->withToken(commercialEntitlementKey($user))->getJson('/api/v1/client/entitlements')
        ->assertStatus(503)->assertHeader('Retry-After', '30')->assertJsonMissingPath('permissions');
    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $user->getKey(), 'type' => 'paid', 'interval' => null]);
});
