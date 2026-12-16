<?php

use App\Domain\Commercial\CommercialAccounts;
use App\Models\User;
use Illuminate\Support\Facades\DB;

it('keeps development and owner access unrestricted while retaining a single free account', function (): void {
    $user = User::factory()->create();
    $accounts = app(CommercialAccounts::class);
    $row = $accounts->current($user);
    expect($accounts->access($user, $row))->toMatchArray(['unrestricted' => true, 'slots' => null]);
    DB::table('commercial_settings')->update(['mode' => 'production']);
    expect($accounts->access($user, $accounts->current($user)))->toMatchArray(['unrestricted' => false, 'slots' => 1, 'onboarding' => 0, 'live' => false]);
    config(['operations.owner_uuid' => $user->getKey()]);
    expect($accounts->access($user, $row))->toMatchArray(['unrestricted' => true, 'slots' => null]);
    $this->assertDatabaseCount('commercial_accounts', 1);
    $this->assertDatabaseCount('commercial_payments', 0);
});

it('rolls back an aborted change including the account event', function (): void {
    $user = User::factory()->create();
    $accounts = app(CommercialAccounts::class);
    expect(fn () => $accounts->locked($user, function () use ($user, $accounts): void {
        $accounts->event($user, 'test.aborted', []);
        throw new InvalidArgumentException('aborted');
    }))->toThrow(InvalidArgumentException::class);
    $this->assertDatabaseCount('commercial_events', 0);
    $this->assertDatabaseCount('commercial_accounts', 0);
});
