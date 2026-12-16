<?php

use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\CommercialGrants;
use App\Domain\Commercial\MarketSlots;
use App\Domain\Commercial\SubscriptionLifecycle;
use App\Models\Exchange;
use App\Models\Market;
use App\Models\MarketSubscription;
use App\Models\User;
use App\Notifications\CommercialNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

function grantAdministrator(): User
{
    $owner = User::factory()->create(['timezone' => 'America/Toronto']);
    config(['operations.owner_uuid' => $owner->getKey()]);

    return $owner;
}

function grantAccessFor(User $user): array
{
    $accounts = app(CommercialAccounts::class);

    return $accounts->access($user, $accounts->current($user));
}

function grantInput(User $user): array
{
    return [
        'user_id' => $user->getKey(), 'type' => 'extension',
        'plan_version_id' => app(CommercialAccounts::class)->plan('professional')->id,
        'ends_at' => '2026-12-21T08:00', 'reason' => 'Partner demonstration',
    ];
}

beforeEach(function (): void {
    $this->travelTo('2026-12-01 13:00:00 UTC');
    $this->withSession(['auth.password_confirmed_at' => time()]);
    Notification::fake();
    DB::table('commercial_settings')->update(['mode' => 'production']);
});

it('requires an owner and a recently confirmed password for grant management', function (): void {
    $owner = grantAdministrator();
    $customer = User::factory()->create();
    $url = route('owner.commercial.grants.index');

    $this->get($url)->assertRedirectToRoute('login');
    $this->actingAs($customer)->post(route('owner.commercial.grants.store'), grantInput($customer))->assertForbidden();
    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => 0])->get($url)->assertRedirectToRoute('password.confirm');
    $this->assertDatabaseCount('commercial_grants', 0);
});

it('grants and revokes lifetime overrides independently of billing while preserving the audit trail', function (): void {
    $owner = grantAdministrator();
    $customer = User::factory()->create();
    $input = ['user_id' => $customer->getKey(), 'type' => 'extension', 'unlimited_slots' => 1,
        'unlimited_onboardings' => 1, 'live_trading' => 1, 'lifetime' => 1, 'reason' => '<script>partner</script>'];
    $this->actingAs($owner)->get(route('owner.commercial.grants.index'))->assertOk()->assertSee('Find account');

    $this->post(route('owner.commercial.grants.store'), $input)->assertRedirectToRoute('owner.commercial.grants.index', ['user_id' => $customer->getKey()]);
    $this->get(route('owner.commercial.grants.index', ['user_id' => $customer->email]))->assertOk()
        ->assertSee($input['reason'])->assertDontSee($input['reason'], false);
    $grant = DB::table('commercial_grants')->firstOrFail();
    $this->assertDatabaseHas('commercial_events', ['actor_id' => $owner->getKey(), 'action' => 'grant.created']);
    expect(grantAccessFor($customer))->toMatchArray(['slots' => null, 'onboarding' => null, 'live' => true, 'grant_end' => null]);
    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $customer->getKey(), 'type' => 'free']);
    $this->assertDatabaseCount('commercial_payments', 0);

    $url = route('owner.commercial.grants.revoke', $grant->id);
    $this->post($url, ['user_id' => $customer->getKey()])->assertSessionHasErrors('revocation_reason');
    $this->post($url, ['user_id' => $owner->getKey(), 'revocation_reason' => 'Wrong user'])->assertNotFound();
    $this->post($url, ['user_id' => $customer->getKey(), 'revocation_reason' => 'Partnership ended'])->assertSessionHasNoErrors();
    expect(grantAccessFor($customer))->toMatchArray(['slots' => 1, 'live' => false, 'grant_id' => null]);
    $this->assertDatabaseHas('commercial_grants', ['id' => $grant->id, 'revoked_by' => $owner->getKey(), 'revocation_reason' => 'Partnership ended']);
    $this->assertDatabaseHas('commercial_events', ['actor_id' => $owner->getKey(), 'action' => 'grant.revoked']);
});

it('rejects invalid grants before changing customer access', function (array $changes, string $error): void {
    $customer = User::factory()->create();
    $this->actingAs(grantAdministrator())->post(route('owner.commercial.grants.store'), [...grantInput($customer), ...$changes])
        ->assertSessionHasErrors($error);

    $this->assertDatabaseCount('commercial_grants', 0);
})->with([
    'no justification' => [['reason' => '  '], 'reason'],
    'missing expiry' => [['ends_at' => null], 'ends_at'],
    'lifetime and end' => [['lifetime' => 1], 'ends_at'],
    'end before start' => [['starts_at' => '2026-12-24T08:00'], 'grant'],
    'nonexistent local time' => [['ends_at' => '2027-03-14T02:30'], 'ends_at'],
    'empty override' => [['plan_version_id' => null], 'grant'],
    'no paid term' => [['type' => 'scheduled'], 'grant'],
    'invalid slots' => [['market_slots' => -1], 'market_slots'],
]);

it('opens at the local start time and sends each expiration notice once', function (): void {
    $customer = User::factory()->create();
    $grants = app(CommercialGrants::class);
    $input = [...grantInput($customer), 'starts_at' => '2026-12-02T08:00', 'market_slots' => 40, 'monthly_onboardings' => 11, 'live_trading' => 0];
    $this->actingAs(grantAdministrator())->post(route('owner.commercial.grants.store'), $input)->assertSessionHasNoErrors();
    $this->assertDatabaseHas('commercial_grants', ['starts_at' => '2026-12-02 13:00:00', 'ends_at' => '2026-12-21 13:00:00']);
    $this->post(route('owner.commercial.grants.store'), $input)->assertSessionHasErrors('grant');
    expect(grantAccessFor($customer)['slots'])->toBe(1);

    $this->travelTo('2026-12-02 13:00:00 UTC');
    expect(grantAccessFor($customer))->toMatchArray(['slots' => 40, 'onboarding' => 11, 'live' => false]);
    $grants->reconcile($customer);
    Notification::assertNothingSent();
    foreach (['2026-12-14 13:00:00 UTC', '2026-12-20 13:00:00 UTC'] as $time) {
        $this->travelTo($time);
        $grants->reconcile($customer);
        $grants->reconcile($customer);
    }
    Notification::assertSentToTimes($customer, CommercialNotice::class, 2);
    $this->travelTo('2026-12-21 13:00:00 UTC');
    expect(grantAccessFor($customer)['slots'])->toBe(1);
    $grants->reconcile($customer);
    $this->assertDatabaseHas('commercial_events', ['action' => 'grant.expired', 'user_id' => $customer->getKey()]);
});

it('honours the existing paid term until a scheduled grant takes over', function (): void {
    $customer = User::factory()->create();
    $end = CarbonImmutable::parse('2026-12-15 00:00:00 UTC');
    $service = app(SubscriptionLifecycle::class);
    $service->recordPayment($customer, 'test:'.Str::uuid7(), app(CommercialAccounts::class)->plan('basic')->id,
        'monthly', $end, CarbonImmutable::now());

    $this->actingAs(grantAdministrator())->post(route('owner.commercial.grants.store'), [...grantInput($customer), 'type' => 'scheduled'])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('commercial_grants', ['starts_at' => '2026-12-15 00:00:00', 'type' => 'scheduled']);
    expect(grantAccessFor($customer)['slots'])->toBe(3);
    $this->travelTo($end);
    $service->expire($customer);
    expect(grantAccessFor($customer))->toMatchArray(['slots' => 25, 'grant_type' => 'scheduled']);
    $this->assertDatabaseCount('commercial_payments', 1);
});

it('retains customer selections or original paid markets when an extension ends', function (bool $choose): void {
    $customer = User::factory()->create();
    $exchange = Exchange::query()->create(['class' => 'kraken', 'name' => 'Kraken', 'config' => '{}']);
    app(SubscriptionLifecycle::class)->recordPayment($customer, 'test:'.Str::uuid7(), app(CommercialAccounts::class)->plan('solo')->id,
        'monthly', CarbonImmutable::parse('2027-01-01 13:00:00 UTC'), CarbonImmutable::now());
    $this->actingAs(grantAdministrator());
    $ids = [];
    foreach (['BTC/USD', 'ETH/USD'] as $symbol) {
        $market = Market::query()->create(['exchange_id' => $exchange->getKey(), 'symbol' => $symbol, 'tick_size' => '0.01']);
        MarketSubscription::query()->create(['market_id' => $market->getKey(), 'user_id' => $customer->getKey(), 'active' => true]);
        $ids[] = $market->getKey();
        if (count($ids) === 1) {
            $this->post(route('owner.commercial.grants.store'), grantInput($customer))->assertSessionHasNoErrors();
        }
    }
    if ($choose) {
        DB::table('commercial_accounts')->where('user_id', $customer->getKey())->update(['retention' => json_encode([$ids[1]])]);
    }

    $this->travelTo('2026-12-21 13:00:00 UTC');
    app(CommercialGrants::class)->reconcile($customer);

    expect(app(MarketSlots::class)->active($customer))->toBe([$ids[(int) $choose]]);
    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $customer->getKey(), 'type' => 'paid', 'retention' => null]);
})->with(['original markets' => false, 'customer selection' => true]);

it('applies an owner adjustment only with a nonzero amount and justification', function (): void {
    $customer = User::factory()->create();
    $this->actingAs(grantAdministrator());
    $url = route('owner.commercial.grants.adjust');
    $data = ['user_id' => $customer->getKey(), 'amount' => 2];
    $this->post($url, $data)->assertSessionHasErrors('adjustment_reason');

    $this->post($url, [...$data, 'adjustment_reason' => 'Replace failed onboarding'])->assertSessionHasNoErrors();

    $this->assertDatabaseHas('commercial_onboarding', ['state' => 'adjusted', 'adjustment' => 2, 'user_id' => $customer->getKey()]);
    $this->get(route('owner.commercial.grants.index', ['user_id' => $customer->getKey()]))->assertOk()->assertSee('Replace failed onboarding');
});
