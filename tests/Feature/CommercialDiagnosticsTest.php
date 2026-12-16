<?php

use App\Domain\Commercial\CommercialAccounts;
use App\Models\Exchange;
use App\Models\Market;
use App\Models\MarketSubscription;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

it('reports effective access by email and UUID without creating an account or revealing private data', function (): void {
    $user = User::factory()->create();
    DB::table('commercial_settings')->update(['mode' => 'production']);

    foreach ([$user->email, $user->getKey()] as $lookup) {
        expect(Artisan::call('trademinator:commercial-status', ['--user' => $lookup, '--json' => true]))->toBe(0);
        $output = Artisan::output();
        $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        expect($report)->toMatchArray(['user_id' => $user->getKey(), 'account_initialized' => false, 'mode' => 'production', 'plan' => 'free'])
            ->and($report['market_slots'])->toMatchArray(['maximum' => 1, 'used' => 0, 'available' => 1])
            ->and($report['onboarding'])->toHaveKey('resets_at')
            ->and($report['permissions']['live_trading'])->toBeFalse()
            ->and($output)->not->toContain($user->email, $user->password);
    }

    $this->assertDatabaseCount('commercial_accounts', 0);
    $this->assertDatabaseCount('commercial_events', 0);
    $this->assertDatabaseCount('commercial_payments', 0);
});

it('shows unrestricted capacity and handles missing lookups without echoing the input', function (): void {
    $user = User::factory()->create();
    app(CommercialAccounts::class)->current($user);
    $this->artisan('trademinator:commercial-status', ['--user' => $user->getKey()])
        ->expectsOutputToContain('unlimited')->assertSuccessful();
    $this->artisan('trademinator:commercial-status')->assertFailed();
    expect(Artisan::call('trademinator:commercial-status', ['--user' => 'absent@example.test', '--json' => true]))->toBe(1)
        ->and(json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR))->toBe(['error' => 'User not found.']);
});

it('checks the commercial defaults and flags unsafe plans, missing accounts and inconsistent recurring terms', function (): void {
    $user = User::factory()->create();
    $this->artisan('trademinator:commercial-doctor')->expectsOutputToContain('account_coverage')->assertFailed();
    $account = app(CommercialAccounts::class)->current($user);
    $this->artisan('trademinator:commercial-doctor')->assertSuccessful();

    DB::table('commercial_plan_versions')->where('id', $account->plan_version_id)->update(['live_trading' => true]);
    DB::table('commercial_accounts')->where('user_id', $user->getKey())->update(['type' => 'paid']);
    DB::table('commercial_currencies')->update(['enabled' => false]);
    expect(Artisan::call('trademinator:commercial-doctor', ['--json' => true]))->toBe(1);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['ok'])->toBeFalse()
        ->and($report['checks'])->toMatchArray(['free_plan' => false, 'account_terms' => false, 'default_currency' => false]);
    $this->assertDatabaseHas('commercial_accounts', ['user_id' => $user->getKey(), 'type' => 'paid', 'interval' => null]);
});

it('reports missing schema without querying dependent data', function (): void {
    Schema::shouldReceive('hasColumns')->andReturnUsing(fn (string $table): bool => $table !== 'commercial_accounts');

    expect(Artisan::call('trademinator:commercial-doctor', ['--json' => true]))->toBe(1);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['checks'])->toMatchArray(['schema.commercial_accounts' => false])->not->toHaveKey('account_terms');
});

it('detects active pending targets for the same account and leaves reservations untouched', function (): void {
    $user = User::factory()->create();
    app(CommercialAccounts::class)->current($user);
    $exchange = Exchange::query()->create(['name' => 'Kraken', 'class' => 'kraken', 'config' => '{}']);
    $market = Market::query()->create(['exchange_id' => $exchange->getKey(), 'symbol' => 'BTC/USD', 'tick_size' => '0.01']);
    $subscription = MarketSubscription::query()->create(['market_id' => $market->getKey(), 'user_id' => $user->getKey(), 'active' => false]);
    DB::table('commercial_reservations')->insert([
        'id' => (string) Str::uuid7(), 'user_id' => $user->getKey(), 'target_market_id' => $market->getKey(),
        'kind' => 'requested', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->artisan('trademinator:commercial-doctor')->assertSuccessful();
    $subscription->update(['active' => true]);
    $this->artisan('trademinator:commercial-doctor')->expectsOutputToContain('pending_targets_inactive')->assertFailed();

    $this->assertDatabaseCount('commercial_reservations', 1);
    expect($subscription->refresh()->active)->toBeTrue();
});
