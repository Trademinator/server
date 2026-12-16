<?php

use App\Domain\Commercial\OnboardingAllowance;
use App\Models\Exchange;
use App\Models\Market;
use App\Models\MarketSubscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function onboardingAccount(string $anchor = '2026-01-31 13:45:03'): object
{
    return (object) ['type' => 'paid', 'interval' => 'annual', 'allowance_anchor' => $anchor];
}

function onboardingAccess(?int $limit = 1): array
{
    return ['unrestricted' => false, 'slug' => 'solo', 'onboarding' => $limit];
}

it('resets annual subscribers at their original UTC monthly anniversary without rollover', function (string $today, string $reset, int $remaining): void {
    $user = User::factory()->create();
    $account = onboardingAccount('2028-01-31 13:45:03');
    $service = app(OnboardingAllowance::class);
    $this->travelTo('2028-02-01 12:00:00 UTC');
    $service->reserve($user, $account, onboardingAccess(3), (string) Str::uuid7());

    $this->travelTo($today.' UTC');

    expect($service->summary($user, $account, onboardingAccess(3)))
        ->toMatchArray(['remaining' => $remaining, 'reset_at' => $reset]);
})->with([
    'just before the leap day reset' => ['2028-02-29 13:45:02', '2028-02-29 13:45:03', 2],
    'leap day reset' => ['2028-02-29 13:45:03', '2028-03-31 13:45:03', 3],
    'thirty day month' => ['2028-04-01 00:00:00', '2028-04-30 13:45:03', 3],
    'following year' => ['2029-02-28 13:45:03', '2029-03-31 13:45:03', 3],
]);

it('uses the complimentary anniversary on Free but preserves paid cycles on a temporary extension', function (): void {
    $this->travelTo('2026-03-10 09:30:00 UTC');
    $user = User::factory()->create();
    $account = onboardingAccount();
    $service = app(OnboardingAllowance::class);
    $access = [...onboardingAccess(), 'grant_id' => (string) Str::uuid7(), 'grant_start' => '2026-03-08 10:30:00'];

    expect($service->summary($user, $account, $access)['reset_at'])->toBe('2026-03-31 13:45:03');
    $account->type = 'free';
    expect($service->summary($user, $account, $access)['reset_at'])->toBe('2026-04-08 10:30:00');
});

it('retains usage on upgrade and rejects excess work without consuming another unit', function (): void {
    $this->travelTo('2026-04-20 16:00:00 UTC');
    $user = User::factory()->create();
    $service = app(OnboardingAllowance::class);
    $account = onboardingAccount();
    $market = (string) Str::uuid7();
    $service->reserve($user, $account, onboardingAccess(), $market);
    $service->completed($market);
    $service->release($market, true);

    expect(fn () => $service->reserve($user, $account, onboardingAccess(), (string) Str::uuid7()))
        ->toThrow(InvalidArgumentException::class, 'exhausted');
    expect($service->summary($user, $account, onboardingAccess(10)))
        ->toMatchArray(['used' => 1, 'remaining' => 9]);
    expect($service->summary($user, $account, onboardingAccess(null))['remaining'])->toBeNull();
    $this->assertDatabaseCount('commercial_onboarding', 1);
});

it('charges only the first account while work is pending and keeps Free restricted to ready markets', function (): void {
    $this->travelTo('2026-04-20 16:00:00 UTC');
    [$first, $second] = User::factory()->count(2)->create();
    $market = (string) Str::uuid7();
    $account = onboardingAccount();
    $service = app(OnboardingAllowance::class);
    $service->reserve($first, $account, onboardingAccess(), $market);

    $service->reserve($second, $account, onboardingAccess(0), $market);
    $service->reserve($first, $account, onboardingAccess(), $market);

    expect($service->summary($second, $account, onboardingAccess())['used'])->toBe(0);
    expect(fn () => $service->reserve($second, $account, [...onboardingAccess(0), 'slug' => 'free'], $market))
        ->toThrow(InvalidArgumentException::class, 'ready markets');
    $this->assertDatabaseCount('commercial_onboarding', 1);
});

it('joins an unmetered shared reservation without starting a second onboarding', function (): void {
    $this->travelTo('2026-04-20 16:00:00 UTC');
    [$first, $second] = User::factory()->count(2)->create();
    $exchange = Exchange::query()->create(['name' => 'Kraken', 'class' => 'kraken', 'config' => '{}']);
    $market = Market::query()->create(['exchange_id' => $exchange->getKey(), 'symbol' => 'BTC/USD', 'tick_size' => '0.01']);
    DB::table('commercial_reservations')->insert([
        'id' => (string) Str::uuid7(), 'user_id' => $first->getKey(), 'target_market_id' => $market->getKey(),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    app(OnboardingAllowance::class)->reserve($second, onboardingAccount(), onboardingAccess(0), $market->getKey());

    $this->assertDatabaseCount('commercial_onboarding', 0);
});

it('distinguishes remaining shared demand from a suspended customer', function (): void {
    $this->travelTo('2026-04-20 16:00:00 UTC');
    [$first, $second] = User::factory()->count(2)->create();
    $service = app(OnboardingAllowance::class);
    $exchange = Exchange::query()->create(['name' => 'Kraken', 'class' => 'kraken', 'config' => '{}']);
    $market = Market::query()->create(['exchange_id' => $exchange->getKey(), 'symbol' => 'BTC/USD', 'tick_size' => '0.01']);
    $service->reserve($first, onboardingAccount(), onboardingAccess(), $market->getKey());
    MarketSubscription::query()->create(['user_id' => $second->getKey(), 'market_id' => $market->getKey(), 'active' => true]);

    $service->release($market->getKey(), false);
    $this->assertDatabaseHas('commercial_onboarding', ['user_id' => $first->getKey(), 'state' => 'reserved']);
    $second->forceFill(['suspended_at' => now()])->save();
    $service->release($market->getKey(), false);
    $this->assertDatabaseHas('commercial_onboarding', ['user_id' => $first->getKey(), 'state' => 'released']);
});

it('refunds server failures but charges voluntary cancellation after work starts exactly once', function (bool $failed, int $remaining, string $state): void {
    $this->travelTo('2026-04-20 16:00:00 UTC');
    $user = User::factory()->create();
    $market = (string) Str::uuid7();
    $service = app(OnboardingAllowance::class);
    $service->reserve($user, onboardingAccount(), onboardingAccess(), $market);
    $service->started($market);
    $this->travel(1)->minute();
    $service->started($market);

    $service->release($market, $failed);
    $service->release($market, true);

    expect($service->summary($user, onboardingAccount(), onboardingAccess())['remaining'])->toBe($remaining);
    $this->assertDatabaseHas('commercial_onboarding', ['state' => $state, 'pending_market_id' => null,
        'started_at' => '2026-04-20 16:00:00', 'market_id' => $market]);
})->with(['failed' => [true, 1, 'refunded'], 'cancelled' => [false, 0, 'cancelled']]);

it('never credits a prior cycle failure to the current month', function (): void {
    $this->travelTo('2026-02-28 13:45:02 UTC');
    $user = User::factory()->create();
    $market = (string) Str::uuid7();
    $service = app(OnboardingAllowance::class);
    $service->reserve($user, onboardingAccount(), onboardingAccess(), $market);

    $this->travel(2)->seconds();
    $service->reserve($user, onboardingAccount(), onboardingAccess(), (string) Str::uuid7());
    $service->release($market, true);

    expect($service->summary($user, onboardingAccount(), onboardingAccess())['remaining'])->toBe(0);
});

it('logs justified adjustments for the current cycle and refuses unauthorized edits', function (): void {
    $this->travelTo('2026-05-15 14:00:00 UTC');
    [$owner, $subject] = User::factory()->count(2)->create();
    config(['operations.owner_uuid' => $owner->getKey()]);
    $service = app(OnboardingAllowance::class);

    expect(fn () => $service->adjust($subject, 1, 'Manual credit', $subject->getKey()))
        ->toThrow(InvalidArgumentException::class, 'owner');
    expect(fn () => $service->adjust($subject, 1, '  ', $owner->getKey()))
        ->toThrow(InvalidArgumentException::class, 'reason');
    $service->adjust($subject, 2, 'Manual credit', $owner->getKey());
    $service->adjust($subject, -1, 'Correct credit', $owner->getKey());

    $this->assertDatabaseCount('commercial_onboarding', 2);
    $this->assertDatabaseHas('commercial_onboarding', ['actor_id' => $owner->getKey(), 'reason' => 'Correct credit', 'adjustment' => -1]);
    $account = DB::table('commercial_accounts')->where('user_id', $subject->getKey())->firstOrFail();
    expect($service->summary($subject, $account, onboardingAccess(3)))->toMatchArray(['adjustment' => 1, 'remaining' => 4]);
    $this->travelTo('2026-06-16 14:00:00 UTC');
    expect($service->summary($subject, $account, onboardingAccess(3)))->toMatchArray(['adjustment' => 0, 'remaining' => 3]);
});
