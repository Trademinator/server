<?php

use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\CreditLedger;
use App\Domain\Commercial\DocumentAcceptance;
use App\Domain\Commercial\MarketHours;
use App\Domain\Commercial\MarketOwnershipConflict;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require_once __DIR__.'/../Support/MarketHoursFixtures.php';

it('purchases one UTC term at exact and partial-hour boundaries', function (string $time, string $until, bool $bonus): void {
    $this->travelTo($time);
    $user = User::factory()->create();
    $this->actingAs($user)->post(route('settings.disclosures'), ['accept' => collect(DocumentAcceptance::DOCUMENTS)->map(fn ($body) => hash('sha256', $body))->all()])->assertSessionHasNoErrors();
    $subscription = marketHoursSubscription($user);
    marketHoursFund($user, 1);
    $instance = (string) Str::uuid7();

    $result = app(MarketHours::class)->claim($user, $subscription->getKey(), $instance);

    expect($result['markets'][0])->toMatchArray(['paid_until' => $until, 'paid' => true, 'permissions' => [
        'intelligence' => true, 'paper_trading' => true, 'live_trading' => true,
    ]]);
    expect(app(CreditLedger::class)->balance($user))->toBe(0);
    $this->assertDatabaseCount('commercial_market_terms', 1);
    $this->assertDatabaseHas('commercial_market_terms', ['activation_bonus' => $bonus]);
})->with([
    ['2026-12-16 10:00:00 UTC', '2026-12-16T11:00:00Z', false],
    ['2026-12-16 10:01:00 UTC', '2026-12-16T12:00:00Z', true],
    ['2026-12-16 10:30:00 UTC', '2026-12-16T12:00:00Z', true],
    ['2026-12-16 10:59:59 UTC', '2026-12-16T12:00:00Z', true],
    ['2026-12-16 23:59:59 UTC', '2026-12-17T01:00:00Z', true],
    ['2026-12-16 05:00:00 America/Toronto', '2026-12-16T11:00:00Z', false],
]);

it('resumes unexpired paid time without another debit or extension after subscription recreation', function (): void {
    $this->travelTo('2026-12-16 10:30:00 UTC');
    $user = User::factory()->create();
    $sub = marketHoursSubscription($user);
    marketHoursFund($user, 3);
    $hours = app(MarketHours::class);
    $instance = (string) Str::uuid7();
    $first = $hours->claim($user, $sub->getKey(), $instance)['markets'][0];
    $hours->stop($user, $first['id'], $instance, 'stopped', false);
    $sub->delete();
    $sub = marketHoursSubscription($user);
    $this->travelTo('2026-12-16 11:59:00 UTC');

    $resumed = $hours->claim($user, $sub->getKey(), (string) Str::uuid7())['markets'][0];

    expect($resumed)->toMatchArray(['id' => $first['id'], 'paid_until' => '2026-12-16T12:00:00Z', 'paid' => true]);
    expect(app(CreditLedger::class)->balance($user))->toBe(2);
    $this->assertDatabaseCount('commercial_market_terms', 1);
});

it('retains the rolling bonus limit across market recreation and allows it after 24 hours', function (): void {
    $this->travelTo('2026-12-16 10:30:00 UTC');
    $user = User::factory()->create();
    $sub = marketHoursSubscription($user);
    marketHoursFund($user, 4);
    $hours = app(MarketHours::class);
    $instance = (string) Str::uuid7();
    $first = $hours->claim($user, $sub->getKey(), $instance)['markets'][0];
    $hours->stop($user, $first['id'], $instance, 'stopped', false);
    $sub->market->delete();
    $sub = marketHoursSubscription($user);
    $this->travelTo('2026-12-17 10:29:59 UTC');
    $again = $hours->claim($user, $sub->getKey(), $instance)['markets'][0];
    expect($again['paid_until'])->toBe('2026-12-17T11:00:00Z');
    $hours->stop($user, $first['id'], $instance, 'stopped', false);
    $this->travelTo('2026-12-17 11:30:00 UTC');

    $eligible = $hours->claim($user, $sub->getKey(), $instance)['markets'][0];

    expect($eligible['paid_until'])->toBe('2026-12-17T13:00:00Z');
    expect(app(CreditLedger::class)->balance($user))->toBe(1);
    expect(DB::table('commercial_market_terms')->orderBy('created_at')->pluck('activation_bonus')->map(fn ($v) => (bool) $v)->all())
        ->toBe([true, false, true]);
});

it('honors a configured bonus window at its exact boundary', function (): void {
    $this->travelTo('2026-12-16 10:30:00 UTC');
    config(['commercial.activation_bonus_window_seconds' => 7200]);
    $user = User::factory()->create();
    $sub = marketHoursSubscription($user);
    marketHoursFund($user, 2);
    $instance = (string) Str::uuid7();
    $hours = app(MarketHours::class);
    $first = $hours->claim($user, $sub->getKey(), $instance)['markets'][0];
    $hours->stop($user, $first['id'], $instance, 'stopped', false);
    $this->travelTo('2026-12-16 12:30:00 UTC');

    expect($hours->claim($user, $sub->getKey(), $instance)['markets'][0]['paid_until'])->toBe('2026-12-16T14:00:00Z');
});

it('refuses a competing instance without charging and permits another market', function (): void {
    $this->travelTo('2026-12-16 10:00:00 UTC');
    $user = User::factory()->create();
    $sub = marketHoursSubscription($user);
    $other = marketHoursSubscription($user, 'BTC/USD');
    marketHoursFund($user, 3);
    $hours = app(MarketHours::class);
    $a = (string) Str::uuid7();
    $b = (string) Str::uuid7();
    $hours->claim($user, $sub->getKey(), $a);

    expect(fn () => $hours->claim($user, $sub->getKey(), $b))->toThrow(MarketOwnershipConflict::class);
    expect(app(CreditLedger::class)->balance($user))->toBe(2);
    expect($hours->claim($user, $other->getKey(), $b)['markets'][1]['owned_by_this_instance'])->toBeTrue();
    $this->assertDatabaseCount('commercial_market_terms', 2);
});

it('renews only affordable markets in fallback-first order even with explicit priorities', function (bool $explicit): void {
    $this->travelTo('2026-12-16 10:00:00 UTC');
    $user = User::factory()->create();
    $subscriptions = collect(['XRP/USD', 'BTC/USD', 'ETH/USD'])->map(fn ($symbol) => marketHoursSubscription($user, $symbol));
    app(CommercialAccounts::class)->current($user);
    DB::table('commercial_accounts')->where('user_id', $user->getKey())->update(['fallback_market_id' => $subscriptions[2]->market_id]);
    marketHoursFund($user, 3);
    $instance = (string) Str::uuid7();
    $hours = app(MarketHours::class);
    foreach ($subscriptions as $sub) {
        $hours->claim($user, $sub->getKey(), $instance);
    }
    if ($explicit) {
        $ids = DB::table('commercial_market_access')->where('user_id', $user->getKey())->orderBy('activated_at')->orderBy('id')->pluck('id')->all();
        $hours->prioritize($user, [$ids[1], $ids[0], $ids[2]]);
    }
    marketHoursFund($user, 2);
    $this->travelTo('2026-12-16 10:59:00 UTC');
    $hours->heartbeat($user, $instance);
    $this->travelTo('2026-12-16 11:00:00 UTC');

    expect($hours->renew($user))->toBe(2);
    expect($hours->renew($user))->toBe(0);
    $paid = collect($hours->snapshot($user, $instance)['markets'])->where('paid', true)->pluck('symbol')->all();
    expect($paid)->toBe($explicit ? ['ETH/USD', 'BTC/USD'] : ['ETH/USD', 'XRP/USD']);
    expect(app(CreditLedger::class)->balance($user))->toBe(0);
    $this->assertDatabaseCount('commercial_market_terms', 5);
})->with([false, true]);

it('stops renewals at the offline grace boundary and never back-charges on reconnect', function (): void {
    $this->travelTo('2026-12-16 10:00:00 UTC');
    $user = User::factory()->create();
    $sub = marketHoursSubscription($user);
    marketHoursFund($user, 10);
    $instance = (string) Str::uuid7();
    $hours = app(MarketHours::class);
    $hours->claim($user, $sub->getKey(), $instance);
    $this->travelTo('2026-12-16 11:00:00 UTC');
    expect($hours->renew($user))->toBe(0);
    expect($hours->snapshot($user, $instance)['markets'][0]['online'])->toBeFalse();
    $this->travelTo('2026-12-16 14:30:00 UTC');

    $result = $hours->heartbeat($user, $instance);

    expect($result['markets'][0]['paid_until'])->toBe('2026-12-16T15:00:00Z');
    expect(app(CreditLedger::class)->balance($user))->toBe(8);
    $this->assertDatabaseCount('commercial_market_terms', 2);
    $this->assertDatabaseHas('commercial_market_terms', ['starts_at' => '2026-12-16 14:30:00']);
});

it('does not replay missed Server billing boundaries while a Client remains within grace', function (): void {
    $this->travelTo('2026-12-16 10:00:00 UTC');
    config(['commercial.offline_grace_seconds' => 18000]);
    $user = User::factory()->create();
    $sub = marketHoursSubscription($user);
    marketHoursFund($user, 10);
    $instance = (string) Str::uuid7();
    $hours = app(MarketHours::class);
    $hours->claim($user, $sub->getKey(), $instance);
    $this->travelTo('2026-12-16 13:25:00 UTC');

    expect($hours->renew($user))->toBe(1);
    expect($hours->snapshot($user, $instance)['markets'][0]['paid_until'])->toBe('2026-12-16T14:00:00Z');
    expect(app(CreditLedger::class)->balance($user))->toBe(8);
    $this->assertDatabaseCount('commercial_market_terms', 2);
});

it('preserves paid time through stopping and retains ownership until safely released', function (string $state): void {
    $this->travelTo('2026-12-16 10:00:00 UTC');
    $user = User::factory()->create();
    $sub = marketHoursSubscription($user);
    marketHoursFund($user, 10);
    $instance = (string) Str::uuid7();
    $hours = app(MarketHours::class);
    $first = $hours->claim($user, $sub->getKey(), $instance)['markets'][0];

    $stopped = $hours->stop($user, $first['id'], $instance, $state, true)['markets'][0];

    expect($stopped)->toMatchArray(['paid' => true, 'paid_until' => '2026-12-16T11:00:00Z', 'renewal_enabled' => false]);
    expect($stopped['permissions']['intelligence'])->toBeFalse();
    expect(fn () => $hours->stop($user, $first['id'], $instance, 'stopped', true))->toThrow(ValidationException::class);
    expect(fn () => $hours->claim($user, $sub->getKey(), (string) Str::uuid7()))->toThrow(MarketOwnershipConflict::class);
    $this->travelTo('2026-12-16 11:15:00 UTC');
    $hours->heartbeat($user, $instance);
    expect($hours->renew($user))->toBe(0);
    expect(app(CreditLedger::class)->balance($user))->toBe(9);
    $hours->stop($user, $first['id'], $instance, 'stopped', false);
    expect($hours->claim($user, $sub->getKey(), (string) Str::uuid7())['markets'][0]['owned_by_this_instance'])->toBeTrue();
})->with(['stopping', 'monitoring']);

it('keeps explicit shutdown stopped despite subsequent heartbeat and top-up', function (): void {
    $this->travelTo('2026-12-16 10:00:00 UTC');
    $user = User::factory()->create();
    $a = marketHoursSubscription($user);
    $b = marketHoursSubscription($user, 'BTC/USD');
    marketHoursFund($user, 2);
    $instance = (string) Str::uuid7();
    $hours = app(MarketHours::class);
    $first = $hours->claim($user, $a->getKey(), $instance)['markets'][0];
    $hours->claim($user, $b->getKey(), $instance);
    $hours->shutdown($user, $instance, [$first['id']]);
    marketHoursFund($user, 10);
    $this->travelTo('2026-12-16 12:00:00 UTC');

    $result = $hours->heartbeat($user, $instance);

    expect(array_column($result['markets'], 'state'))->toBe(['stopping', 'stopped']);
    expect(array_column($result['markets'], 'renewal_enabled'))->toBe([false, false]);
    expect(app(CreditLedger::class)->balance($user))->toBe(10);
    $this->assertDatabaseCount('commercial_market_terms', 2);
});

it('charges the fallback like every paid market and grants only free paper after its paid time expires', function (): void {
    $this->travelTo('2026-12-16 10:00:00 UTC');
    $user = User::factory()->create();
    $sub = marketHoursSubscription($user);
    app(CommercialAccounts::class)->current($user);
    DB::table('commercial_accounts')->where('user_id', $user->getKey())->update(['fallback_market_id' => $sub->market_id]);
    marketHoursFund($user, 1);
    $instance = (string) Str::uuid7();
    $hours = app(MarketHours::class);
    $paid = $hours->claim($user, $sub->getKey(), $instance)['markets'][0];
    expect($paid)->toMatchArray(['paid' => true, 'free_fallback' => false]);
    $this->travelTo('2026-12-16 11:00:00 UTC');

    $free = $hours->heartbeat($user, $instance)['markets'][0];

    expect($free)->toMatchArray(['paid' => false, 'free_fallback' => true, 'permissions' => [
        'intelligence' => true, 'paper_trading' => true, 'live_trading' => false,
    ]]);
    expect(app(CreditLedger::class)->balance($user))->toBe(0);
    $this->assertDatabaseCount('commercial_market_terms', 1);
});

it('recovers after cache loss without losing ownership, paid time, or charging twice', function (): void {
    $this->travelTo('2026-12-16 10:30:00 UTC');
    $user = User::factory()->create();
    $sub = marketHoursSubscription($user);
    marketHoursFund($user, 2);
    $instance = (string) Str::uuid7();
    $hours = app(MarketHours::class);
    $hours->claim($user, $sub->getKey(), $instance);
    Cache::store('array')->flush();

    expect($hours->heartbeat($user, $instance)['markets'][0]['paid_until'])->toBe('2026-12-16T12:00:00Z');
    expect(fn () => $hours->claim($user, $sub->getKey(), (string) Str::uuid7()))->toThrow(MarketOwnershipConflict::class);
    expect(app(CreditLedger::class)->balance($user))->toBe(1);
    $this->assertDatabaseCount('commercial_market_terms', 1);
});

it('rolls back both the claim and debit if recording the paid term fails', function (): void {
    $this->travelTo('2026-12-16 10:00:00 UTC');
    $user = User::factory()->create();
    $sub = marketHoursSubscription($user);
    marketHoursFund($user, 2);
    DB::unprepared("CREATE TRIGGER reject_term BEFORE INSERT ON commercial_market_terms BEGIN SELECT RAISE(ABORT, 'Term failure'); END");

    expect(fn () => app(MarketHours::class)->claim($user, $sub->getKey(), (string) Str::uuid7()))->toThrow(QueryException::class);

    expect(app(CreditLedger::class)->balance($user))->toBe(2);
    $this->assertDatabaseCount('commercial_credit_entries', 1);
    $this->assertDatabaseEmpty('commercial_market_access');
    $this->assertDatabaseEmpty('commercial_client_instances');
});

it('does not bill inactive or pending subscriptions and never rewrites paid history', function (): void {
    $this->travelTo('2026-12-16 10:00:00 UTC');
    $user = User::factory()->create();
    $sub = marketHoursSubscription($user);
    marketHoursFund($user, 3);
    $instance = (string) Str::uuid7();
    $hours = app(MarketHours::class);
    $hours->claim($user, $sub->getKey(), $instance);
    $sub->update(['active' => false]);
    $this->travelTo('2026-12-16 11:00:00 UTC');

    expect($hours->heartbeat($user, $instance)['markets'][0]['permissions']['intelligence'])->toBeFalse();
    expect(app(CreditLedger::class)->balance($user))->toBe(2);
    expect(fn () => $hours->claim($user, $sub->getKey(), $instance))->toThrow(ValidationException::class);
    expect(fn () => DB::table('commercial_market_terms')->update(['activation_bonus' => true]))->toThrow(QueryException::class);
    expect(fn () => DB::table('commercial_market_terms')->delete())->toThrow(QueryException::class);
});

it('gives every already active free market its first partial hour on funding', function (string $time, string $until, bool $bonus): void {
    $this->travelTo('2026-12-17 10:00:00 UTC');
    $user = User::factory()->create();
    $hours = app(MarketHours::class);
    $instance = (string) Str::uuid7();
    $fallback = marketHoursSubscription($user);
    app(CommercialAccounts::class)->current($user);
    DB::table('commercial_accounts')->where('user_id', $user->getKey())->update(['fallback_market_id' => $fallback->market_id]);
    $hours->claim($user, $fallback->getKey(), $instance);
    $hours->claim($user, marketHoursSubscription($user, 'BTC/USD')->getKey(), $instance);
    $this->travelTo($time);
    $reference = (string) Str::uuid7();
    app(CreditLedger::class)->issue($user, $reference, 100, ['origin' => 'owner_grant', 'reference' => $reference], 'Acceptance test', $user->getKey());

    $markets = $hours->heartbeat($user, $instance)['markets'];
    expect(array_column($markets, 'paid_until'))->toBe([$until, $until]);
    expect($hours->renew($user))->toBe(0);
    expect(app(CreditLedger::class)->balance($user))->toBe(98);
    expect(DB::table('commercial_market_terms')->where('activation_bonus', $bonus)->count())->toBe(2);
})->with([
    ['2026-12-17 10:20:01 UTC', '2026-12-17T12:00:00Z', true],
    ['2026-12-17 11:00:00 UTC', '2026-12-17T12:00:00Z', false],
]);

it('uses the same rolling bonus clock when an expired market returns from free', function (string $time, string $until): void {
    $this->travelTo('2026-12-16 10:20:00 UTC');
    $user = User::factory()->create();
    $hours = app(MarketHours::class);
    $instance = (string) Str::uuid7();
    marketHoursFund($user, 1);
    $hours->claim($user, marketHoursSubscription($user)->getKey(), $instance);
    $this->travelTo($time);
    $hours->heartbeat($user, $instance);
    marketHoursFund($user, 3);
    expect($hours->renew($user))->toBe(1);
    expect($hours->snapshot($user, $instance)['markets'][0]['paid_until'])->toBe($until);
    expect(app(CreditLedger::class)->balance($user))->toBe(2);
})->with([
    ['2026-12-17 10:19:59 UTC', '2026-12-17T11:00:00Z'],
    ['2026-12-17 10:20:00 UTC', '2026-12-17T12:00:00Z'],
]);

it('does not extend a delayed renewal when funding preceded paid expiry', function (int $initial): void {
    $this->travelTo('2026-12-17 10:00:00 UTC');
    $user = User::factory()->create();
    $hours = app(MarketHours::class);
    $instance = (string) Str::uuid7();
    marketHoursFund($user, $initial);
    $hours->claim($user, marketHoursSubscription($user)->getKey(), $instance);
    $this->travelTo('2026-12-17 10:45:00 UTC');
    marketHoursFund($user, 2);
    $this->travelTo('2026-12-17 11:00:03 UTC');
    expect($hours->heartbeat($user, $instance)['markets'][0]['paid_until'])->toBe('2026-12-17T12:00:00Z');
    expect(DB::table('commercial_market_terms')->where('activation_bonus', true)->count())->toBe(0);
})->with([1, 2]);
