<?php

use App\Domain\Commercial\CreditBalanceCache;
use App\Domain\Commercial\CreditLedger;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    // Deliberately avoid the feature suite's enclosing transaction: exercise committed cache writes.
    $this->artisan('migrate', ['--force' => true])->assertSuccessful();
});

it('invalidates the visible balance on every ledger revision and rebuilds a lost cache', function (): void {
    $this->travelTo('2026-12-16 10:30:00 UTC');
    $user = User::factory()->create();
    $ledger = app(CreditLedger::class);
    $cache = app(CreditBalanceCache::class);
    $ledger->issue($user, 'grant', 5, ['origin' => 'promotion', 'reference' => 'grant'], 'Campaign');
    expect($cache->balance($user))->toBe(5);
    $oldKey = 'commercial:balance:'.$user->getKey().':1';
    expect(Cache::store('array')->get($oldKey))->toBe(5);
    $entry = $ledger->debit($user, 'hour', 1, 'Market hour');
    Cache::store('array')->put($oldKey, 99, 3600);

    expect($cache->balance($user))->toBe(4);
    $ledger->reverse($user, $entry->id, 'correction', 'Correct duplicate charge');
    expect($cache->balance($user))->toBe(5);
    Cache::store('array')->flush();
    expect($cache->balance($user))->toBe(5);
    $this->travelTo('2026-12-16 11:00:00 UTC');
    expect(Cache::store('array')->get('commercial:balance:'.$user->getKey().':3'))->toBeNull();
});

it('never publishes a rolled-back balance even when its revision is reused', function (): void {
    $user = User::factory()->create();
    $ledger = app(CreditLedger::class);
    $cache = app(CreditBalanceCache::class);
    $ledger->issue($user, 'grant', 5, ['origin' => 'promotion', 'reference' => 'grant'], 'Campaign');
    $cache->balance($user);

    try {
        DB::transaction(function () use ($user, $ledger, $cache): void {
            $ledger->debit($user, 'rolled-back-hour', 4, 'Market hours');
            expect($cache->balance($user))->toBe(1);
            throw new RuntimeException('Rollback');
        });
    } catch (RuntimeException) {
    }
    $ledger->debit($user, 'committed-hour', 1, 'Market hour');

    expect($cache->balance($user))->toBe(4);
    expect(Cache::store('array')->get('commercial:balance:'.$user->getKey().':2'))->toBe(4);
});

it('uses the database balance when Redis is unavailable', function (): void {
    $user = User::factory()->create();
    app(CreditLedger::class)->issue($user, 'grant', 8, ['origin' => 'promotion', 'reference' => 'grant'], 'Campaign');
    Exceptions::fake();
    Cache::shouldReceive('store')->once()->andThrow(new RuntimeException('Cache offline'));

    expect(app(CreditBalanceCache::class)->balance($user))->toBe(8);

    Exceptions::assertReported(RuntimeException::class);
});
