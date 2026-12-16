<?php

use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\CommercialGrants;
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
        ->assertSee('Eligible for live trading. The Client still requires separate authorization.');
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
    $this->post(route('subscription.fallback'), ['market_id' => null])->assertRedirectToRoute('subscription.index');
    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $user->getKey(), 'fallback_market_id' => null]);
});

it('records a downgrade selection and lets the customer cancel and resume future renewal without taking payment', function (): void {
    $this->freezeTime();
    DB::table('commercial_settings')->update(['mode' => 'production']);
    $user = User::factory()->create();
    $now = CarbonImmutable::now('UTC');
    app(SubscriptionLifecycle::class)->recordPayment($user, 'test:page', app(CommercialAccounts::class)->plan('basic')->id, 'monthly', $now->addMonth(), $now);
    $keep = accountPageMarket($user, 'BTC/USD');
    accountPageMarket($user, 'ETH/USD');
    $this->actingAs($user)->get(route('subscription.index'))->assertOk()->assertSee('Next renewal');

    $data = ['plan' => 'solo', 'interval' => 'annual'];
    $this->post(route('subscription.schedule'), $data)->assertSessionHasErrors('subscription');
    $this->post(route('subscription.schedule'), [...$data, 'keep' => [$keep]])->assertRedirectToRoute('subscription.index');
    $this->get(route('subscription.index'))->assertOk()->assertSee('Undo scheduled change');
    $this->post(route('subscription.cancel'))->assertSessionHasErrors('confirm');
    $this->post(route('subscription.cancel'), ['confirm' => 1])->assertRedirectToRoute('subscription.index');
    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $user->getKey(), 'status' => 'cancelling', 'scheduled_change' => null]);
    $this->post(route('subscription.resume'))->assertRedirectToRoute('subscription.index');
    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $user->getKey(), 'status' => 'active', 'type' => 'paid']);
    $this->assertDatabaseCount('commercial_payments', 1);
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
