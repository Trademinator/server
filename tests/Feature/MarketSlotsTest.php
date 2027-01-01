<?php

use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\MarketReadiness;
use App\Domain\Commercial\MarketSlots;
use App\Domain\Commercial\OnboardingAllowance;
use App\Jobs\CollectMarketFeed;
use App\Models\Exchange;
use App\Models\Market;
use App\Models\MarketFeed;
use App\Models\User;
use App\Notifications\CommercialNotice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

function slotCustomer(string $slug = 'solo'): User
{
    $user = User::factory()->create();
    $accounts = app(CommercialAccounts::class);
    $accounts->current($user);
    if ($slug !== 'free') {
        DB::table('commercial_accounts')->where('user_id', $user->getKey())->update([
            'type' => 'paid', 'interval' => 'monthly', 'plan_version_id' => $accounts->plan($slug)->id, 'ends_at' => now()->addMonths(2),
        ]);
    }

    return $user;
}

function slotMarket(string $symbol): Market
{
    $exchange = Exchange::query()->firstOrCreate(['class' => 'bitso'], ['name' => 'Bitso', 'config' => '{}']);
    $market = Market::query()->create(['exchange_id' => $exchange->getKey(), 'symbol' => $symbol, 'tick_size' => '0.01']);
    MarketFeed::query()->create(['market_id' => $market->getKey(), 'status' => 'ready', 'selected_period' => '15m']);

    return $market;
}

function assignSlot(User $user, Market $market, ?Market $current = null): bool
{
    return app(CommercialAccounts::class)->locked($user, fn (object $account): bool => app(MarketSlots::class)->assign($user, $account, $market, $current?->getKey())->active);
}

beforeEach(function (): void {
    $this->travelTo('2026-12-16 10:00:00 UTC');
    Notification::fake();
    DB::table('commercial_settings')->update(['mode' => 'production']);
    $this->readyMarkets = [];
    $this->mock(MarketReadiness::class, function ($mock): void {
        $mock->shouldReceive('ready')->andReturnUsing(fn (string $id): bool => in_array($id, $this->readyMarkets, true));
        $mock->shouldReceive('delisted')->andReturnUsing(fn (string $id): bool => MarketFeed::find($id)?->status === 'delisted');
    });
});

it('allows multiple ready markets after credit activation without buying market hours', function (): void {
    $user = slotCustomer('free');
    DB::table('commercial_settings')->update(['credits_started_at' => now()]);
    $first = slotMarket('BTC/USD');
    $second = slotMarket('ETH/USD');
    $this->readyMarkets = [$first->getKey(), $second->getKey()];

    expect(assignSlot($user, $first))->toBeTrue()
        ->and(assignSlot($user, $second))->toBeTrue()
        ->and(app(MarketSlots::class)->active($user))->toHaveCount(2);
    $this->assertDatabaseEmpty('commercial_market_terms');
    $this->assertDatabaseEmpty('commercial_credit_entries');
});

it('checks capacity atomically and allows ready replacements without spending credits', function (): void {
    $user = slotCustomer('free');
    $a = slotMarket('BTC/USD');
    $b = slotMarket('ETH/USD');
    $this->readyMarkets = [$a->getKey()];
    expect(assignSlot($user, $a))->toBeTrue();
    expect(assignSlot($user, $a))->toBeTrue();
    expect(fn () => assignSlot($user, $b, $a))->toThrow(InvalidArgumentException::class);
    $this->readyMarkets = [$a->getKey(), $b->getKey()];
    expect(fn () => assignSlot($user, $b))->toThrow(InvalidArgumentException::class);
    expect(assignSlot($user, $b, $a))->toBeTrue();
    expect(app(MarketSlots::class)->active($user))->toBe([$b->getKey()]);
    $this->assertDatabaseCount('commercial_onboarding', 0);
});

it('keeps the old market, restarts an interrupted deadline and confirms exactly once', function (): void {
    $user = slotCustomer();
    $a = slotMarket('BTC/USD');
    $b = slotMarket('ETH/USD');
    $c = slotMarket('XRP/USD');
    $slots = app(MarketSlots::class);
    $this->readyMarkets = [$a->getKey()];
    assignSlot($user, $a);
    expect(assignSlot($user, $b, $a))->toBeFalse();
    $id = DB::table('commercial_reservations')->value('id');
    expect(fn () => assignSlot($user, $c, $a))->toThrow(InvalidArgumentException::class);
    expect(fn () => $slots->confirm($user, $id))->toThrow(InvalidArgumentException::class);
    expect($slots->active($user))->toBe([$a->getKey()]);
    $this->readyMarkets = [$b->getKey()];
    $this->artisan('trademinator:commercial-reconcile')->assertSuccessful();
    $this->assertDatabaseHas('commercial_reservations', ['deadline_at' => now()->addDays(7)]);
    $this->travel(3)->days();
    $this->readyMarkets = [];
    expect(fn () => $slots->confirm($user, $id))->toThrow(InvalidArgumentException::class);
    $this->assertDatabaseHas('commercial_reservations', ['deadline_at' => null]);
    $this->travel(2)->days();
    $this->readyMarkets = [$b->getKey()];
    $slots->reconcile($user);
    $this->assertDatabaseHas('commercial_reservations', ['deadline_at' => now()->addDays(7)]);
    $this->travel(6)->days();
    $slots->reconcile($user);
    $slots->reconcile($user);
    Notification::assertSentToTimes($user, CommercialNotice::class, 3);
    $slots->confirm($user, $id);
    expect($slots->active($user))->toBe([$b->getKey()]);
    expect(fn () => $slots->confirm($user, $id))->toThrow(InvalidArgumentException::class);
    $this->assertDatabaseCount('commercial_reservations', 0);
    $this->assertDatabaseHas('commercial_onboarding', ['state' => 'completed']);
});

it('allows one ready temporary market in an otherwise reserved slot and keeps it after timeout', function (): void {
    $user = slotCustomer();
    $a = slotMarket('BTC/USD');
    $b = slotMarket('ETH/USD');
    $slots = app(MarketSlots::class);
    $this->readyMarkets = [$a->getKey()];
    expect(assignSlot($user, $b))->toBeFalse();
    $id = DB::table('commercial_reservations')->value('id');
    expect(fn () => assignSlot($user, $a))->toThrow(InvalidArgumentException::class);
    expect(fn () => $slots->fill(slotCustomer(), $id, $a->getKey()))->toThrow(InvalidArgumentException::class);
    $slots->fill($user, $id, $a->getKey());
    $this->readyMarkets = [$b->getKey()];
    $slots->reconcile($user);
    $this->travel(7)->days();
    $slots->reconcile($user);
    expect($slots->active($user))->toBe([$a->getKey()]);
    $this->assertDatabaseCount('commercial_reservations', 0);
});

it('uses a temporary market through an intelligence outage and releases a confirmed delisting', function (): void {
    $user = slotCustomer();
    $a = slotMarket('BTC/USD');
    $b = slotMarket('ETH/USD');
    $slots = app(MarketSlots::class);
    $this->readyMarkets = [$a->getKey(), $b->getKey()];
    assignSlot($user, $a);
    app(CommercialAccounts::class)->setFallback($user, $a->getKey());
    $fallbackChangedAt = DB::table('commercial_accounts')->where('user_id', $user->getKey())->value('fallback_changed_at');
    expect($fallbackChangedAt)->not->toBeNull();
    expect(fn () => $slots->temporary($user, $a->getKey(), $b->getKey()))->toThrow(InvalidArgumentException::class);
    $this->readyMarkets = [$b->getKey()];
    $slots->temporary($user, $a->getKey(), $b->getKey());
    expect($slots->active($user))->toBe([$b->getKey()]);
    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $user->getKey(),
        'fallback_market_id' => $a->getKey(), 'fallback_changed_at' => $fallbackChangedAt]);
    $this->assertDatabaseCount('commercial_onboarding', 0);
    $this->readyMarkets = [$a->getKey(), $b->getKey()];
    $slots->reconcile($user);
    $slots->confirm($user, DB::table('commercial_reservations')->value('id'));
    MarketFeed::whereKey($a->getKey())->update(['status' => 'delisted']);
    $this->artisan('trademinator:commercial-reconcile')->assertSuccessful();
    expect($slots->active($user))->toBe([]);
    $this->assertDatabaseHas('market_feeds', ['market_id' => $a->getKey(), 'status' => 'delisted']);
});

it('charges only the first shared requester and refunds on exchange failure', function (): void {
    $a = slotCustomer();
    $b = slotCustomer();
    $market = slotMarket('BTC/USD');
    $slots = app(MarketSlots::class);
    assignSlot($a, $market);
    assignSlot($b, $market);
    app(OnboardingAllowance::class)->started($market->getKey());
    $this->assertDatabaseCount('commercial_onboarding', 1);
    $slots->dismiss($a, DB::table('commercial_reservations')->where('user_id', $a->getKey())->value('id'));
    $this->assertDatabaseHas('commercial_onboarding', ['state' => 'started']);
    MarketFeed::whereKey($market->getKey())->update(['status' => 'blocked']);
    $slots->reconcile($b);
    $this->assertDatabaseHas('commercial_onboarding', ['user_id' => $a->getKey(), 'state' => 'refunded']);
    $this->assertDatabaseCount('commercial_reservations', 0);
});

it('removes suspended demand and keeps a second customer’s reservation running', function (): void {
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->getKey()]);
    $a = slotCustomer();
    $b = slotCustomer();
    $market = slotMarket('BTC/USD');
    assignSlot($a, $market);
    assignSlot($b, $market);
    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])
        ->put(route('owner.users.update', $a), ['operation' => 'suspend', 'reason' => 'Test review'])->assertSessionHasNoErrors();
    $this->assertDatabaseMissing('commercial_reservations', ['user_id' => $a->getKey()]);
    $this->assertDatabaseHas('commercial_reservations', ['user_id' => $b->getKey()]);
    expect($market->feed()->value('status'))->not->toBe('idle');
});

it('activates credit subscriptions on the ten-minute check and sends one ready notice', function (): void {
    $user = slotCustomer('free');
    DB::table('commercial_settings')->update(['credits_started_at' => now()]);
    $market = slotMarket('ETH/USD');
    expect(assignSlot($user, $market))->toBeFalse();
    $this->readyMarkets = [$market->getKey()];
    $this->travel(9)->minutes();
    $this->artisan('trademinator:commercial-reconcile --scheduled')->assertSuccessful();
    expect(app(MarketSlots::class)->active($user))->toBe([]);
    $this->travel(1)->minutes();
    $this->artisan('trademinator:commercial-reconcile --scheduled')->assertSuccessful();
    $this->artisan('trademinator:commercial-reconcile')->assertSuccessful();
    expect(app(MarketSlots::class)->active($user))->toBe([$market->getKey()]);
    $this->assertDatabaseCount('commercial_reservations', 0);
    Notification::assertSentToTimes($user, CommercialNotice::class, 1);
    Notification::assertSentTo($user, CommercialNotice::class, fn ($notice) => $notice->title === 'Market ready'
        && in_array('mail', $notice->via($user), true) && ! str_contains($notice->message, 'Confirm'));
});

it('checks active and preparing markets for delisting only on the half hour', function (): void {
    $user = slotCustomer('free');
    DB::table('commercial_settings')->update(['credits_started_at' => now()]);
    $active = slotMarket('BTC/USD');
    $pending = slotMarket('ETH/USD');
    $this->readyMarkets = [$active->getKey()];
    expect(assignSlot($user, $active))->toBeTrue();
    expect(assignSlot($user, $pending))->toBeFalse();
    DB::table('commercial_accounts')->where('user_id', $user->getKey())->update(['fallback_market_id' => $active->getKey()]);
    MarketFeed::whereIn('market_id', [$active->getKey(), $pending->getKey()])->update(['status' => 'delisted']);
    $slots = app(MarketSlots::class);
    foreach ([10, 20, 29] as $minute) {
        $this->travelTo("2026-12-16 10:{$minute}:00 UTC");
        $this->artisan('trademinator:commercial-reconcile --scheduled')->assertSuccessful();
        expect($slots->active($user))->toBe([$active->getKey()]);
        $this->assertDatabaseCount('commercial_reservations', 1);
    }
    $this->travelTo('2026-12-16 10:30:00 UTC');
    $this->artisan('trademinator:commercial-reconcile --scheduled')->assertSuccessful();
    expect($slots->active($user))->toBe([]);
    $this->assertDatabaseCount('commercial_reservations', 0);
    Notification::assertSentTo($user, CommercialNotice::class, fn ($notice) => $notice->title === 'Market delisted');
});

it('queues a first collection once and shares preparation until the published model is ready', function (): void {
    config(['queue.default' => 'database']);
    Queue::fake([CollectMarketFeed::class]);
    $a = slotCustomer('free');
    $b = slotCustomer('free');
    DB::table('commercial_settings')->update(['credits_started_at' => now()]);
    $market = slotMarket('XRP/USD');
    $market->feed()->delete();
    expect(assignSlot($a, $market))->toBeFalse()
        ->and(assignSlot($b, $market))->toBeFalse();
    Queue::assertPushed(CollectMarketFeed::class, 1);
    $this->assertDatabaseCount('commercial_reservations', 2);
    $this->assertDatabaseCount('market_feeds', 1);
    $this->assertDatabaseEmpty('commercial_market_terms');
    $slots = app(MarketSlots::class);
    $market->feed()->update(['status' => 'error']);
    $slots->reconcile($a);
    $this->assertDatabaseCount('commercial_reservations', 2);
    $market->feed()->update(['status' => 'ready']);
    $this->readyMarkets = [$market->getKey()];
    $slots->reconcile($a);
    $slots->reconcile($b);
    expect($slots->active($a))->toContain($market->getKey())
        ->and($slots->active($b))->toContain($market->getKey());
    $this->assertDatabaseEmpty('commercial_reservations');
    $this->assertDatabaseEmpty('commercial_market_terms');
    Queue::assertPushed(CollectMarketFeed::class, 1);
});
