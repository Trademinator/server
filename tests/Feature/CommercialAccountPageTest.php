<?php

use App\Domain\Commercial\BillingCurrencies;
use App\Domain\Commercial\CommercialGrants;
use App\Domain\Commercial\CommercialSettings;
use App\Domain\Commercial\CreditLedger;
use App\Domain\Commercial\CreditPackages;
use App\Domain\Commercial\DocumentAcceptance;
use App\Domain\Commercial\MarketReadiness;
use App\Domain\Commercial\RecurringSubscriptions;
use App\Models\Exchange;
use App\Models\Market;
use App\Models\MarketFeed;
use App\Models\MarketSubscription;
use App\Models\User;
use App\Notifications\CommercialNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

function accountPageMarket(User $user, string $symbol, bool $active = true): string
{
    $exchange = Exchange::query()->firstOrCreate(['class' => 'kraken'], ['name' => 'Kraken', 'config' => '{}']);
    $market = Market::query()->create(['exchange_id' => $exchange->getKey(), 'symbol' => $symbol, 'tick_size' => '0.01']);
    MarketFeed::query()->create(['market_id' => $market->getKey(), 'status' => 'ready', 'selected_period' => '1m']);
    MarketSubscription::query()->create(['user_id' => $user->getKey(), 'market_id' => $market->getKey(), 'active' => $active]);

    return $market->getKey();
}

it('requires a verified account for subscription details and changes', function (): void {
    $this->get(route('subscription.index'))->assertRedirectToRoute('login');
    $this->actingAs(User::factory()->unverified()->create());
    $this->get(route('subscription.index'))->assertRedirectToRoute('verification.notice');
    $this->post(route('subscription.fallback'), ['market_id' => null])->assertRedirectToRoute('verification.notice');
});

it('shows development access without lifting the trading authorization requirement or creating payments', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('subscription.index'))->assertOk()
        ->assertSee('Development mode')->assertSee('Unlimited')->assertDontSee('Cancel automatic renewal')
        ->assertSee('Live trading is unavailable under your current access.')
        ->assertDontSee('Eligible for live trading.');

    $this->post(route('settings.disclosures'), [
        'accept' => collect(DocumentAcceptance::LIVE)->mapWithKeys(fn (string $key) => [$key => DocumentAcceptance::digest($key)])->all(),
    ])->assertSessionHasNoErrors();

    $this->get(route('subscription.index'))->assertOk()
        ->assertSee('Eligible for live trading. The Client still requires separate authorization.')
        ->assertDontSee('Live trading is unavailable under your current access.');
    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $user->getKey(), 'type' => 'free']);
    $this->post(route('subscription.schedule'), ['plan' => 'solo', 'interval' => 'monthly'])
        ->assertSessionHasErrors('subscription');
    $this->assertDatabaseCount('commercial_payments', 0);
    Http::assertNothingSent();
});

it('shows and acknowledges only the customer’s own subscription notices', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $notice = $user->notifications()->create(['id' => (string) Str::uuid(), 'type' => CommercialNotice::class,
        'data' => ['title' => 'Access update', 'message' => '<script>unsafe()</script>']]);
    $private = $other->notifications()->create(['id' => (string) Str::uuid(), 'type' => CommercialNotice::class,
        'data' => ['title' => 'Private notification', 'message' => 'Other customer']]);

    $this->actingAs($user)->get(route('subscription.index'))->assertOk()
        ->assertSee('Access update')->assertSee('<script>unsafe()</script>')->assertDontSee('<script>unsafe()</script>', false)
        ->assertDontSee('Private notification');
    $this->post(route('subscription.read'), ['notification_id' => $private->getKey()])->assertNotFound();
    $this->post(route('subscription.read'), ['notification_id' => $notice->getKey()])->assertRedirectToRoute('subscription.index');
    expect($notice->refresh()->read_at)->not->toBeNull();
    expect($private->refresh()->read_at)->toBeNull();
});

it('displays a pending replacement and prevents another customer from managing it', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $source = accountPageMarket($user, 'ETH/USD');
    $target = accountPageMarket($user, 'BTC/USD', false);
    $id = (string) Str::uuid7();
    DB::table('commercial_reservations')->insert(['id' => $id, 'user_id' => $user->getKey(),
        'target_market_id' => $target, 'current_market_id' => $source, 'created_at' => now(), 'updated_at' => now()]);

    $this->actingAs($other)->get(route('subscription.index'))->assertOk()->assertDontSee('Pending markets');
    $this->post(route('subscription.confirm'), ['reservation_id' => $id])->assertNotFound();
    $this->post(route('subscription.dismiss'), ['reservation_id' => $id])->assertNotFound();
    $this->post(route('subscription.replace'), ['current_market_id' => $source, 'exchange' => 'kraken', 'symbol' => 'BTC/USD'])->assertNotFound();
    $this->actingAs($user)->get(route('subscription.index'))->assertOk()
        ->assertSee('Pending markets')->assertSee('BTC/USD')->assertSee('ETH/USD')->assertDontSee('Confirm switch');
    DB::table('commercial_reservations')->where('id', $id)->update(['ready_at' => now(), 'deadline_at' => now()->addDays(7)]);
    $this->get(route('subscription.index'))->assertOk()->assertSee('Confirm switch');
    $this->post(route('subscription.dismiss'), ['reservation_id' => $id])->assertRedirectToRoute('subscription.index');
    $this->assertDatabaseMissing('commercial_reservations', ['id' => $id]);
    $this->assertDatabaseHas('market_subscriptions', ['market_id' => $source, 'active' => true]);
    $this->assertDatabaseHas('market_subscriptions', ['market_id' => $target, 'active' => false]);
    Http::assertNothingSent();
});

it('saves a fallback from active eligible markets and allows a return to automatic selection', function (): void {
    $user = User::factory()->create();
    $market = accountPageMarket($user, 'ETH/USD');
    $this->mock(MarketReadiness::class, function ($mock) use ($market): void {
        $mock->shouldReceive('ready')->with($market)->andReturnTrue();
        $mock->shouldReceive('delisted')->andReturnFalse();
    });

    $this->actingAs($user)->post(route('subscription.fallback'), ['market_id' => $market])->assertRedirectToRoute('subscription.index');
    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $user->getKey(), 'fallback_market_id' => $market]);
    $this->post(route('subscription.fallback'), ['market_id' => null])->assertSessionHasErrors('market_id');
    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $user->getKey(), 'fallback_market_id' => $market]);
});

it('schedules both package directions and pauses recurring billing without removing markets or credits', function (): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    DB::table('commercial_credit_packages')->update(['purchasable' => true]);
    $user = User::factory()->create();
    $service = app(RecurringSubscriptions::class);
    $purchase = $service->start($user, 'basic', 'USD');
    $receipt = ['provider' => 'stripe', 'environment' => 'sandbox', 'reference' => 'page-initial',
        'amount_minor' => 4600, 'currency' => 'USD', 'occurred_at' => '2027-01-31T12:00:00Z'];
    $service->confirmPayment($user, $purchase->id, $receipt);
    accountPageMarket($user, 'BTC/USD');
    accountPageMarket($user, 'ETH/USD');
    $this->actingAs($user)->get(route('subscription.index'))->assertOk()->assertSee('Next renewal');
    $this->post(route('subscription.schedule'), ['plan' => 'starter', 'interval' => 'annual'])->assertSessionHasErrors('interval');
    $this->post(route('subscription.schedule'), ['plan' => 'starter'])->assertSessionHasNoErrors();
    $this->post(route('subscription.schedule'), ['plan' => 'enterprise'])->assertSessionHasNoErrors();
    $this->get(route('subscription.index'))->assertOk()->assertSee('A package or currency change is scheduled');
    $this->post(route('subscription.pause'))->assertSessionHasErrors('confirm');
    $this->post(route('subscription.pause'), ['confirm' => 1])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('commercial_recurring_subscriptions', ['user_id' => $user->getKey(), 'status' => 'paused']);
    $this->post(route('subscription.resume'), ['confirm' => 1])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('commercial_recurring_subscriptions', ['user_id' => $user->getKey(), 'status' => 'paused']);
    $this->post(route('subscription.cancel'))->assertSessionHasErrors('confirm');
    $this->post(route('subscription.cancel'), ['confirm' => 1])->assertSessionHasNoErrors();
    $this->post(route('subscription.resume'), ['confirm' => 1])->assertSessionHasErrors('subscription');
    $this->assertDatabaseHas('commercial_recurring_subscriptions', ['user_id' => $user->getKey(), 'status' => 'cancelled']);
    expect($user->subscriptions()->where('active', true)->count())->toBe(2);
    expect(app(CreditLedger::class)->balance($user))->toBe(3750);
    $this->assertDatabaseCount('commercial_credit_entries', 1);
    Http::assertNothingSent();
});

it('records which market to keep after a temporary extension', function (): void {
    DB::table('commercial_settings')->update(['mode' => 'production']);
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->getKey()]);
    $user = User::factory()->create();
    app(CommercialGrants::class)->issue($owner, $user, ['type' => 'extension', 'reason' => 'Page test', 'market_slots' => 2,
        'ends_at' => CarbonImmutable::now('UTC')->addMonth()]);
    $keep = accountPageMarket($user, 'BTC/USD');
    accountPageMarket($user, 'ETH/USD');

    $this->actingAs($user)->get(route('subscription.index'))->assertOk()->assertSee('After complimentary access ends');
    $this->post(route('subscription.retain'), ['keep' => [$keep]])->assertRedirectToRoute('subscription.index');
    $stored = DB::table('commercial_accounts')->where('user_id', $user->getKey())->value('retention');
    expect(json_decode($stored, true, flags: JSON_THROW_ON_ERROR))->toBe([$keep]);
});

it('shows the same Free permissions on the subscription page while respecting separate trainer access', function (): void {
    $user = User::factory()->create();
    DB::table('commercial_settings')->update(['mode' => 'production']);
    config(['human_training.enabled' => true, 'human_training.trainer_uuids' => [$user->getKey()]]);

    $this->actingAs($user)->get(route('subscription.index'))->assertOk()
        ->assertSee('Paper trading is available.')->assertSee('Live trading is unavailable under your current access.')
        ->assertSee('Human training is enabled for your account.')->assertDontSee('Eligible for live trading.');
});

it('requires confirmation and the verified country for recurring currency changes', function (): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    DB::table('commercial_credit_packages')->update(['purchasable' => true]);
    $user = User::factory()->create();
    $service = app(RecurringSubscriptions::class);
    $purchase = $service->start($user, 'starter', 'USD');
    $service->confirmPayment($user, $purchase->id, ['provider' => 'paypal', 'environment' => 'sandbox', 'reference' => 'currency-page',
        'amount_minor' => 920, 'currency' => 'USD', 'occurred_at' => '2027-01-31T12:00:00Z']);
    $packages = app(CreditPackages::class);
    $packages->update('starter', $user->getKey(), ['revision' => app(CommercialSettings::class)->current()->revision,
        'purchasable' => true, 'prices' => ['USD' => ['one_time' => '10.00', 'recurring' => '9.20'], 'CAD' => ['one_time' => '17.00', 'recurring' => '15.25']]]);
    $input = ['currency' => 'CAD', 'price_id' => $packages->current('starter')->id, 'amount_minor' => 1525];
    $this->actingAs($user)->post(route('subscription.currency'), $input)->assertSessionHasErrors('confirm');
    $this->post(route('subscription.currency'), [...$input, 'confirm' => 1, 'country' => 'CA'])->assertSessionHasErrors('subscription');
    app(BillingCurrencies::class)->recordVerifiedCountry($user, 'CA', 'paypal', 'verified-country');
    $this->get(route('subscription.index'))->assertOk()->assertSee('CAD 15.25');
    $this->post(route('subscription.currency'), [...$input, 'confirm' => 1])->assertSessionHasNoErrors();

    $subscription = $service->current($user);
    expect(json_decode($subscription->scheduled_change, true)['currency'])->toBe('CAD');
    expect($subscription->next_renewal_at)->toBe('2027-02-28 12:00:00');
    expect(app(CreditLedger::class)->balance($user))->toBe(750);
});

it('shows active markets without slot controls after credit cutover', function (): void {
    $user = User::factory()->create();
    accountPageMarket($user, 'ETH/USD');
    DB::table('commercial_settings')->update(['credits_started_at' => now()]);
    $this->mock(MarketReadiness::class)->shouldReceive('choices')->andReturn([]);
    $this->actingAs($user)->get(route('subscription.index'))->assertOk()
        ->assertSee('Active markets')->assertSee('Renewal priority')->assertSee('Fallback market')
        ->assertDontSee('Markets in use')->assertDontSee('Market slots used')->assertDontSee('Pending markets')
        ->assertDontSee('Replace a market')->assertDontSee('Use a temporary market');
});

it('lists only the customer’s preparing markets in credit mode without legacy slot controls', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    DB::table('commercial_settings')->update(['credits_started_at' => now()]);
    foreach ([[$user, 'ETH/USD'], [$other, 'XRP/CAD']] as [$customer, $symbol]) {
        DB::table('commercial_reservations')->insert(['id' => (string) Str::uuid7(), 'user_id' => $customer->getKey(),
            'target_market_id' => accountPageMarket($customer, $symbol, false), 'kind' => 'requested',
            'created_at' => now(), 'updated_at' => now()]);
    }
    $this->actingAs($user)->get(route('subscription.index'))->assertOk()
        ->assertSee('Preparing intelligence')->assertSee('no hourly credits')->assertSee('ETH/USD')
        ->assertDontSee('XRP/CAD')->assertDontSee('Confirm switch')->assertDontSee('Use temporarily');
});
