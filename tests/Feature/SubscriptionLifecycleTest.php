<?php

use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\MarketReadiness;
use App\Domain\Commercial\SubscriptionLifecycle;
use App\Models\Exchange;
use App\Models\Market;
use App\Models\MarketFeed;
use App\Models\MarketSubscription;
use App\Models\User;
use App\Notifications\CommercialNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

function commercialPaidCustomer(string $slug = 'basic'): User
{
    $user = User::factory()->create();
    DB::table('commercial_settings')->update(['mode' => 'production']);
    $version = app(CommercialAccounts::class)->plan($slug);
    app(SubscriptionLifecycle::class)->recordPayment($user, 'provider:first', $version->id, 'monthly',
        CarbonImmutable::parse('2027-02-28 12:00:00 UTC'), CarbonImmutable::parse('2027-01-31 12:00:00 UTC'));

    return $user;
}

/** @return list<string> */
function commercialPaidMarkets(User $user): array
{
    $readiness = Mockery::mock(MarketReadiness::class);
    $readiness->shouldReceive('ready')->andReturn(true);
    $readiness->shouldReceive('delisted')->andReturn(false);
    app()->instance(MarketReadiness::class, $readiness);
    $exchange = Exchange::query()->create(['class' => 'kraken', 'name' => 'Kraken', 'config' => '{}']);
    $ids = [];
    foreach (['BTC/USD', 'ETH/USD', 'XRP/USD'] as $symbol) {
        $market = Market::query()->create(['exchange_id' => $exchange->getKey(), 'symbol' => $symbol, 'tick_size' => '0.01']);
        $ids[] = $market->market_id;
        MarketFeed::query()->create(['market_id' => $market->market_id, 'selected_period' => '1h', 'status' => 'ready']);
        MarketSubscription::query()->create(['user_id' => $user->user_id, 'market_id' => $market->market_id, 'active' => true]);
    }

    return $ids;
}

it('records a verified renewal once and rejects replays with conflicting recipients, changed terms and stale dates', function (): void {
    $this->travelTo('2027-02-01 12:00 UTC');
    $user = commercialPaidCustomer();
    $this->travelTo('2027-02-28 12:00 UTC');
    $other = User::factory()->create();
    $service = app(SubscriptionLifecycle::class);
    $version = app(CommercialAccounts::class)->plan('basic')->id;
    $through = CarbonImmutable::parse('2027-03-31 12:00 UTC');
    $paid = CarbonImmutable::now();

    $service->recordPayment($user, 'provider:renew', $version, 'monthly', $through, $paid);
    $service->recordPayment($user, 'provider:renew', $version, 'monthly', $through, $paid);

    expect(fn () => $service->recordPayment($other, 'provider:renew', $version, 'monthly', $through, $paid))->toThrow(InvalidArgumentException::class);
    expect(fn () => $service->recordPayment($user, 'provider:renew', $version, 'monthly', $through->addMonth(), $paid))->toThrow(InvalidArgumentException::class);
    expect(fn () => $service->recordPayment($user, 'provider:stale', $version, 'monthly', $through->addMonth(), $paid->subDay()))->toThrow(InvalidArgumentException::class);
    expect(fn () => $service->recordPayment($user, 'provider:manual', $version, 'manual', $through, $paid))->toThrow(InvalidArgumentException::class);
    $this->assertDatabaseCount('commercial_payments', 2);
    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $user->getKey(), 'ends_at' => '2027-03-31 12:00:00', 'allowance_anchor' => '2027-01-31 12:00:00']);
});

it('applies a verified upgrade immediately without resetting the anniversary or changing the paid deadline', function (): void {
    $this->travelTo('2027-02-12 12:00 UTC');
    $user = commercialPaidCustomer('solo');
    $service = app(SubscriptionLifecycle::class);
    $next = app(CommercialAccounts::class)->plan('starter')->id;

    expect(fn () => $service->schedule($user, 'starter', 'monthly', []))->toThrow(InvalidArgumentException::class);
    $service->recordPayment($user, 'provider:upgrade', $next, 'monthly', CarbonImmutable::parse('2027-02-28 12:00 UTC'), CarbonImmutable::now());

    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $user->getKey(), 'plan_version_id' => $next,
        'allowance_anchor' => '2027-01-31 12:00:00', 'ends_at' => '2027-02-28 12:00:00']);
    $this->assertDatabaseHas('commercial_events', ['user_id' => $user->getKey(), 'action' => 'subscription.upgraded']);
});

it('applies a selected downgrade and interval switch only on verified renewal', function (): void {
    $this->travelTo('2027-02-02 00:00 UTC');
    $user = commercialPaidCustomer();
    $ids = commercialPaidMarkets($user);
    $service = app(SubscriptionLifecycle::class);
    $solo = app(CommercialAccounts::class)->plan('solo')->id;
    $through = CarbonImmutable::parse('2028-02-28 12:00 UTC');

    expect(fn () => $service->schedule($user, 'solo', 'annual', []))->toThrow(InvalidArgumentException::class);
    expect(fn () => $service->schedule($user, 'solo', 'annual', [$user->getKey()]))->toThrow(InvalidArgumentException::class);
    $service->schedule($user, 'solo', 'annual', [$ids[2]]);
    expect(fn () => $service->recordPayment($user, 'provider:change', $solo, 'annual', $through, CarbonImmutable::now()))->toThrow(InvalidArgumentException::class);
    expect($user->subscriptions()->where('active', true)->count())->toBe(3);
    $this->travelTo('2027-02-28 12:00 UTC');
    $service->recordPayment($user, 'provider:change', $solo, 'annual', $through, CarbonImmutable::now());

    expect($user->subscriptions()->where('active', true)->pluck('market_id')->all())->toBe([$ids[2]]);
    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $user->getKey(), 'interval' => 'annual',
        'plan_version_id' => $solo, 'scheduled_change' => null, 'ends_at' => '2028-02-28 12:00:00']);
    $this->assertDatabaseCount('market_subscriptions', 3);
});

it('expires exactly once, preserves a changed Free selection and restores the previous market selections through day thirty', function (): void {
    $this->travelTo('2027-02-01 12:00 UTC');
    Notification::fake();
    $user = commercialPaidCustomer();
    $ids = commercialPaidMarkets($user);
    $service = app(SubscriptionLifecycle::class);
    DB::table('commercial_accounts')->where('user_id', $user->getKey())->update(['fallback_market_id' => $ids[1]]);
    $this->travelTo('2027-02-28 12:00 UTC');
    $service->expire($user);
    $service->expire($user);
    expect($user->subscriptions()->where('active', true)->pluck('market_id')->all())->toBe([$ids[1]]);
    Notification::assertSentToTimes($user, CommercialNotice::class, 1);

    $user->subscriptions()->update(['active' => false]);
    $market = Market::query()->create(['exchange_id' => Exchange::query()->value('exchange_id'), 'symbol' => 'ADA/USD', 'tick_size' => '0.01']);
    MarketFeed::query()->create(['market_id' => $market->getKey(), 'status' => 'ready', 'selected_period' => '1h']);
    $user->subscriptions()->create(['market_id' => $market->getKey(), 'active' => true]);
    $this->travelTo('2027-03-30 12:00 UTC');
    $service->recordPayment($user, 'provider:recover', app(CommercialAccounts::class)->plan('basic')->id, 'monthly',
        CarbonImmutable::parse('2027-04-30 12:00 UTC'), CarbonImmutable::now());

    $this->assertEqualsCanonicalizing([$ids[0], $ids[2], $market->getKey()], $user->subscriptions()->where('active', true)->pluck('market_id')->all());
    $this->assertDatabaseCount('commercial_onboarding', 0);
    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $user->getKey(), 'type' => 'paid', 'recovery' => null]);
    Notification::assertSentToTimes($user, CommercialNotice::class, 2);
});

it('anchors the recovery deadline to paid expiry even if the scheduler was offline', function (): void {
    $this->travelTo('2027-02-01 12:00 UTC');
    Notification::fake();
    $user = commercialPaidCustomer();
    $ids = commercialPaidMarkets($user);
    $service = app(SubscriptionLifecycle::class);
    DB::table('commercial_accounts')->where('user_id', $user->getKey())->update(['fallback_market_id' => $ids[2]]);

    $this->travelTo('2027-03-30 12:00:01 UTC');
    $service->recordPayment($user, 'provider:late', app(CommercialAccounts::class)->plan('basic')->id, 'monthly',
        CarbonImmutable::parse('2027-04-30 12:00 UTC'), CarbonImmutable::now());

    expect($user->subscriptions()->where('active', true)->pluck('market_id')->all())->toBe([$ids[2]]);
    $this->assertDatabaseCount('market_subscriptions', 3);
    $this->assertDatabaseHas('commercial_accounts', ['type' => 'paid', 'user_id' => $user->user_id, 'allowance_anchor' => '2027-03-30 12:00:01']);
    $this->assertDatabaseMissing('commercial_events', ['action' => 'subscription.recovered']);
});

it('honours a cancellation at period end and allows resumption until then', function (): void {
    $this->travelTo('2027-02-10 12:00 UTC');
    Notification::fake();
    $user = commercialPaidCustomer();
    $service = app(SubscriptionLifecycle::class);
    $service->cancel($user);
    $service->expire($user);
    $this->assertDatabaseHas('commercial_accounts', ['type' => 'paid', 'status' => 'cancelling']);
    $service->resume($user);
    $this->assertDatabaseHas('commercial_accounts', ['type' => 'paid', 'status' => 'active']);

    $service->cancel($user);
    $this->travelTo('2027-02-28 12:00 UTC');
    $service->expire($user);

    $this->assertDatabaseHas('commercial_accounts', ['type' => 'free', 'recovery' => null]);
    expect(fn () => $service->resume($user))->toThrow(InvalidArgumentException::class);
});

it('reverses only the current payment and never restores a reversed subscription on replay', function (string $reason): void {
    $this->travelTo('2027-02-10 12:00 UTC');
    Notification::fake();
    $user = commercialPaidCustomer();
    $service = app(SubscriptionLifecycle::class);

    expect(fn () => $service->reverse($user, 'provider:reverse', 'provider:wrong', $reason))->toThrow(InvalidArgumentException::class);
    $service->reverse($user, 'provider:reverse', 'provider:first', $reason);
    $service->reverse($user, 'provider:reverse', 'provider:first', $reason);
    $service->recordPayment($user, 'provider:first', app(CommercialAccounts::class)->plan('basic')->id, 'monthly',
        CarbonImmutable::parse('2027-02-28 12:00 UTC'), CarbonImmutable::parse('2027-01-31 12:00 UTC'));

    $this->assertDatabaseHas('commercial_accounts', ['type' => 'free', 'recovery' => null]);
    $this->assertDatabaseHas('commercial_events', ['action' => 'subscription.'.$reason]);
    $this->assertDatabaseCount('commercial_payments', 2);
    Notification::assertSentToTimes($user, CommercialNotice::class, 1);
})->with(['refunded', 'revoked']);

it('keeps a discontinued plan renewable only for an existing paid customer', function (): void {
    $this->travelTo('2027-02-01 00:00 UTC');
    $user = commercialPaidCustomer();
    $version = app(CommercialAccounts::class)->plan('basic');
    $service = app(SubscriptionLifecycle::class);
    DB::table('commercial_plans')->where('slug', 'basic')->update(['status' => 'discontinued', 'purchasable' => false]);
    $this->travelTo('2027-02-28 12:00 UTC');
    $through = CarbonImmutable::parse('2027-03-31 12:00 UTC');
    $service->recordPayment($user, 'provider:renew', $version->id, 'monthly', $through, CarbonImmutable::now());

    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $user->user_id, 'ends_at' => '2027-03-31 12:00:00']);
    $new = User::factory()->create();
    expect(fn () => $service->recordPayment($new, 'provider:new', $version->id, 'monthly', $through, CarbonImmutable::now()))->toThrow(InvalidArgumentException::class);
    $this->assertDatabaseMissing('commercial_payments', ['reference' => 'provider:new']);
});

it('keeps pending and failed attempts separate from effective paid privileges until the deadline', function (): void {
    $this->travelTo('2027-02-27 12:00 UTC');
    Notification::fake();
    $user = commercialPaidCustomer();
    $service = app(SubscriptionLifecycle::class);
    $service->recordAttempt($user, 'provider:pending', 'pending');
    $service->recordAttempt($user, 'provider:failed', 'failed');
    $service->recordAttempt($user, 'provider:failed', 'failed');
    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $user->user_id, 'type' => 'paid', 'ends_at' => '2027-02-28 12:00:00']);
    Notification::assertSentToTimes($user, CommercialNotice::class, 1);
    $this->travelTo('2027-02-28 12:00 UTC');

    $service->recordAttempt($user, 'provider:retry', 'failed');

    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $user->user_id, 'type' => 'free']);
    $this->assertDatabaseHas('commercial_events', ['action' => 'payment.pending']);
    $this->assertDatabaseCount('commercial_payments', 4);
});

it('applies explicit downgrade selection if the expiry sweep runs before renewal', function (): void {
    $this->travelTo('2027-02-15 12:00 UTC');
    Notification::fake();
    $user = commercialPaidCustomer();
    $ids = commercialPaidMarkets($user);
    DB::table('commercial_accounts')->where('user_id', $user->getKey())->update(['fallback_market_id' => $ids[1]]);
    $service = app(SubscriptionLifecycle::class);
    $service->schedule($user, 'solo', 'monthly', [$ids[0]]);
    $this->travelTo('2027-02-28 12:00 UTC');
    $service->expire($user);

    $service->recordPayment($user, 'provider:renew', app(CommercialAccounts::class)->plan('solo')->id,
        'monthly', CarbonImmutable::parse('2027-03-31 12:00 UTC'), CarbonImmutable::now());

    expect($user->subscriptions()->where('active', true)->pluck('market_id')->all())->toBe([$ids[0]]);
});

it('never removes markets from an unrestricted development account during expiry', function (): void {
    $this->travelTo('2027-02-01 00:00 UTC');
    Notification::fake();
    $user = commercialPaidCustomer();
    commercialPaidMarkets($user);
    DB::table('commercial_settings')->update(['mode' => 'development']);
    $this->travelTo('2027-02-28 12:00 UTC');

    app(SubscriptionLifecycle::class)->expire($user);

    expect($user->subscriptions()->where('active', true)->count())->toBe(3);
});

it('requires the current price revision when the owner discontinues grandfathering', function (): void {
    $this->travelTo('2027-02-05 00:00 UTC');
    $user = commercialPaidCustomer();
    $service = app(SubscriptionLifecycle::class);
    $original = app(CommercialAccounts::class)->plan('basic');
    $version = (array) DB::table('commercial_plan_versions')->where('id', $original->id)->firstOrFail();
    $replacement = (string) Str::uuid7();
    DB::table('commercial_plan_versions')->insert([...$version, 'id' => $replacement, 'version' => 2,
        'prices' => '{"USD":{"monthly":"15.00","annual":"165.00"}}', 'grandfather_existing' => false]);
    DB::table('commercial_plans')->where('id', $original->plan_id)->update(['current_version' => 2]);
    $this->travelTo('2027-02-28 12:00 UTC');
    $through = CarbonImmutable::parse('2027-03-31 12:00 UTC');

    expect(fn () => $service->recordPayment($user, 'provider:obsolete', $original->id, 'monthly', $through, CarbonImmutable::now()))
        ->toThrow(InvalidArgumentException::class);
    $service->recordPayment($user, 'provider:current', $replacement, 'monthly', $through, CarbonImmutable::now());

    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $user->getKey(), 'plan_version_id' => $replacement]);
    $this->assertDatabaseMissing('commercial_payments', ['reference' => 'provider:obsolete']);
});
