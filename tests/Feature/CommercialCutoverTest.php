<?php

use App\Domain\Commercial\CreditLedger;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('previews without writes and retires legacy plans only once', function () {
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->getKey()]);
    $command = 'trademinator:commercial-cutover';
    $this->artisan($command)->assertSuccessful();
    expect(DB::table('commercial_settings')->value('credits_started_at'))->toBeNull();
    $revision = DB::table('commercial_settings')->value('revision');
    foreach ([1, 2] as $attempt) {
        $this->artisan($command, ['--apply' => true, '--owner' => $owner->getKey()])->assertSuccessful();
    }
    expect(DB::table('commercial_settings')->value('revision'))->toEqual($revision + 1)
        ->and(DB::table('commercial_plans')->pluck('slug')->all())->toBe(['free']);
    $this->assertDatabaseHas('commercial_credit_wallets', ['user_id' => $owner->getKey()]);
});

it('settles remaining sandbox units atomically without affecting live purchases', function (bool $keep) {
    $user = User::factory()->create();
    $actor = (string) Str::uuid();
    $ledger = app(CreditLedger::class);
    foreach (['sandbox', 'live'] as $env) {
        $ledger->issue($user, $env, 9, ['origin' => 'one_time_purchase', 'provider' => 'stripe',
            'environment' => $env, 'amount_minor' => 500, 'currency' => 'USD', 'reference' => $env,
            'acquired_at' => now()->subDays($env === 'sandbox' ? 2 : 1)->toIso8601String()], 'purchase');
    }
    $ledger->debit($user, 'spent', 3, 'paid hours');
    DB::beginTransaction();
    expect($ledger->settleSandbox($user, $keep, $actor))->toBe(6);
    DB::rollBack();
    expect($ledger->balance($user))->toBe(15);
    expect($ledger->settleSandbox($user, $keep, $actor))->toBe(6);
    expect($ledger->settleSandbox($user, $keep, $actor))->toBe(0);
    expect($ledger->balance($user))->toBe($keep ? 15 : 9);
})->with([true, false]);
