<?php

use App\Domain\Commercial\CreditLedger;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

it('creates one empty wallet without changing existing commercial accounts', function (): void {
    $user = User::factory()->create();
    $ledger = app(CreditLedger::class);

    expect($ledger->balance($user))->toBe(0);
    $ledger->wallet($user);
    $ledger->wallet($user);

    $this->assertDatabaseCount('commercial_credit_wallets', 1);
    $this->assertDatabaseEmpty('commercial_credit_entries');
    $this->assertDatabaseEmpty('commercial_accounts');
});

it('consumes source priority before FIFO and retains acquisition provenance', function (): void {
    $this->travelTo(now()->setDate(2026, 12, 16)->startOfDay());
    $user = User::factory()->create();
    $ledger = app(CreditLedger::class);
    $sources = [
        ['origin' => 'one_time_purchase', 'reference' => 'sale', 'provider' => 'stripe', 'environment' => 'live', 'amount_minor' => 750, 'currency' => 'CAD', 'acquired_at' => '2026-01-01T00:00:00Z'],
        ['origin' => 'recurring_purchase', 'reference' => 'renewal', 'provider' => 'paypal', 'environment' => 'sandbox', 'amount_minor' => 460, 'currency' => 'USD', 'acquired_at' => '2026-02-01T00:00:00Z'],
        ['origin' => 'compensation', 'reference' => 'outage'],
        ['origin' => 'owner_grant', 'reference' => 'grant'],
        ['origin' => 'promotion', 'reference' => 'newer', 'acquired_at' => '2026-12-02T00:00:00Z'],
        ['origin' => 'promotion', 'reference' => 'older', 'acquired_at' => '2026-12-01T00:00:00Z'],
    ];
    foreach ($sources as $source) {
        $ledger->issue($user, 'issue:'.$source['reference'], 2, $source, 'Test acquisition', $user->getKey());
    }

    $debit = $ledger->debit($user, 'market-hours:1', 11, 'Market hours');
    $used = DB::table('commercial_credit_allocations as a')->join('commercial_credit_lots as l', 'l.id', '=', 'a.lot_id')
        ->where('a.entry_id', $debit->id)->orderBy('a.id')->get(['l.source_reference', 'a.delta']);

    expect($used->pluck('source_reference')->all())->toBe(['older', 'newer', 'grant', 'outage', 'renewal', 'sale']);
    expect($used->pluck('delta')->all())->toBe([-2, -2, -2, -2, -2, -1]);
    expect($ledger->balance($user))->toBe(1);
    $this->assertDatabaseHas('commercial_credit_lots', ['source_reference' => 'sale', 'amount_minor' => 750, 'currency' => 'CAD', 'environment' => 'live']);
    $this->assertDatabaseHas('commercial_credit_lots', ['source_reference' => 'renewal', 'environment' => 'sandbox']);
    $this->assertDatabaseHas('commercial_credit_entries', ['id' => $debit->id, 'sequence' => 7, 'balance_after' => 1]);
});

it('uses deterministic FIFO ties and handles more than one allocation batch', function (): void {
    $this->freezeTime();
    $user = User::factory()->create();
    $ledger = app(CreditLedger::class);
    for ($i = 0; $i < 102; $i++) {
        $ledger->issue($user, 'promo:'.$i, 1, ['origin' => 'promotion', 'reference' => 'promo:'.$i], 'Campaign');
    }

    $entry = $ledger->debit($user, 'bulk-hours', 101, 'Active markets');

    $this->assertDatabaseHas('commercial_credit_entries', ['id' => $entry->id, 'delta' => -101, 'balance_after' => 1]);
    expect(DB::table('commercial_credit_allocations')->where('entry_id', $entry->id)->count())->toBe(101);
    $last = DB::table('commercial_credit_lots')->where('source_reference', 'promo:101')->firstOrFail();
    $this->assertDatabaseHas('commercial_credit_lot_balances', ['lot_id' => $last->id, 'remaining' => 1]);
});

it('keeps credits usable without expiry in development and production modes', function (string $mode): void {
    $user = User::factory()->create();
    DB::table('commercial_settings')->update(['mode' => $mode]);
    $ledger = app(CreditLedger::class);
    $ledger->issue($user, 'promo', 3, ['origin' => 'promotion', 'reference' => 'promo'], 'Campaign');
    $this->travel(20)->years();

    $ledger->debit($user, 'later', 2, 'Market hours');

    expect($ledger->balance($user))->toBe(1);
})->with(['development', 'production']);

it('deduplicates issuance by operation and by source even after consumption', function (): void {
    $user = User::factory()->create();
    $ledger = app(CreditLedger::class);
    $source = ['origin' => 'promotion', 'reference' => 'redemption'];
    $entry = $ledger->issue($user, 'issue', 5, $source, 'Campaign');
    $ledger->debit($user, 'spend', 5, 'Hours');

    expect($ledger->issue($user, 'issue', 5, $source, 'Campaign')->id)->toBe($entry->id);
    expect($ledger->issue($user, 'recovery', 5, $source, 'Campaign')->id)->toBe($entry->id);
    expect(fn () => $ledger->issue($user, 'recovery', 5, ['origin' => 'promotion', 'reference' => 'another-source'], 'Campaign'))
        ->toThrow(InvalidArgumentException::class);

    expect($ledger->balance($user))->toBe(0);
    $this->assertDatabaseCount('commercial_credit_entries', 2);
    $this->assertDatabaseCount('commercial_credit_lots', 1);
});

it('rejects conflicting idempotency payloads and cross-user reuse without changing balances', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();
    $ledger = app(CreditLedger::class);
    $source = ['origin' => 'promotion', 'reference' => 'redemption'];
    $entry = $ledger->issue($user, 'issue', 5, $source, 'Campaign');

    expect(fn () => $ledger->issue($user, 'issue', 6, $source, 'Campaign'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $ledger->issue($other, 'issue', 5, $source, 'Campaign'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $ledger->issue($other, 'other-issue', 5, $source, 'Campaign'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $ledger->reverse($other, $entry->id, 'steal', 'Correction'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $ledger->debit($user, 'issue', 1, 'Hours'))->toThrow(InvalidArgumentException::class);

    expect($ledger->balance($user))->toBe(5);
    expect($ledger->balance($other))->toBe(0);
    $this->assertDatabaseCount('commercial_credit_wallets', 1);
    $this->assertDatabaseCount('commercial_credit_entries', 1);
});

it('treats case-sensitive operation and provider references as distinct', function (): void {
    $user = User::factory()->create();
    $ledger = app(CreditLedger::class);
    $ledger->issue($user, 'Reference', 2, ['origin' => 'promotion', 'reference' => 'Source'], 'Campaign');
    $ledger->issue($user, 'reference', 2, ['origin' => 'promotion', 'reference' => 'source'], 'Campaign');

    expect($ledger->balance($user))->toBe(4);
    $this->assertDatabaseCount('commercial_credit_entries', 2);
});

it('keeps sandbox and live payments separate without issuing a capture twice under another purchase origin', function (): void {
    $user = User::factory()->create();
    $ledger = app(CreditLedger::class);
    $source = ['origin' => 'one_time_purchase', 'reference' => 'capture', 'provider' => 'stripe', 'environment' => 'sandbox', 'amount_minor' => 1000, 'currency' => 'USD'];
    $ledger->issue($user, 'sandbox', 10, $source, 'Confirmed payment');
    $ledger->issue($user, 'live', 10, array_replace($source, ['environment' => 'live']), 'Confirmed payment');

    expect(fn () => $ledger->issue($user, 'duplicate-capture', 10, array_replace($source, ['origin' => 'recurring_purchase']), 'Confirmed payment'))
        ->toThrow(InvalidArgumentException::class);
    $ledger->debit($user, 'hours', 15, 'Market hours');

    expect($ledger->balance($user))->toBe(5);
    $this->assertDatabaseCount('commercial_credit_lots', 2);
});

it('rejects invalid quantities without creating a wallet or entries', function (mixed $quantity): void {
    $user = User::factory()->create();

    expect(fn () => app(CreditLedger::class)->issue($user, 'invalid', $quantity, ['origin' => 'promotion', 'reference' => 'promo'], 'Campaign'))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => app(CreditLedger::class)->debit($user, 'invalid-debit', $quantity, 'Hours'))
        ->toThrow(InvalidArgumentException::class);

    $this->assertDatabaseEmpty('commercial_credit_wallets');
    $this->assertDatabaseEmpty('commercial_credit_entries');
})->with([0, -1, CreditLedger::MAX_BALANCE + 1, 1.25, '5', true, null]);

it('rejects invalid or incomplete acquisition provenance', function (array $source): void {
    $user = User::factory()->create();

    expect(fn () => app(CreditLedger::class)->issue($user, 'invalid', 10, $source, 'Campaign'))->toThrow(InvalidArgumentException::class);

    $this->assertDatabaseEmpty('commercial_credit_entries');
})->with([
    'unknown origin' => [['origin' => 'transfer', 'reference' => 'x']],
    'empty reference' => [['origin' => 'promotion', 'reference' => ' ']],
    'expiry forbidden' => [['origin' => 'promotion', 'reference' => 'x', 'expires_at' => '2027-01-01']],
    'transfer forbidden' => [['origin' => 'promotion', 'reference' => 'x', 'recipient' => 'someone']],
    'unverified payment' => [['origin' => 'one_time_purchase', 'reference' => 'x']],
    'non-sale money' => [['origin' => 'owner_grant', 'reference' => 'x', 'amount_minor' => 100]],
    'ambiguous time' => [['origin' => 'promotion', 'reference' => 'x', 'acquired_at' => '2026-01-01']],
    'future time' => [['origin' => 'promotion', 'reference' => 'x', 'acquired_at' => '2099-01-01T00:00:00Z']],
    'invalid calendar date' => [['origin' => 'promotion', 'reference' => 'x', 'acquired_at' => '2026-02-31T00:00:00Z']],
    'fractional money' => [['origin' => 'one_time_purchase', 'reference' => 'x', 'provider' => 'stripe', 'environment' => 'live', 'amount_minor' => 1.25, 'currency' => 'USD']],
]);

it('requires an owner actor and records the reason for a manual credit grant', function (): void {
    $user = User::factory()->create();
    $source = ['origin' => 'owner_grant', 'reference' => 'manual'];
    $ledger = app(CreditLedger::class);

    expect(fn () => $ledger->issue($user, 'manual', 5, $source, 'Owner adjustment'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $ledger->issue($user, 'manual', 5, $source, '', $user->getKey()))->toThrow(InvalidArgumentException::class);
    $entry = $ledger->issue($user, 'manual', 5, $source, 'Owner adjustment', $user->getKey());

    $this->assertDatabaseHas('commercial_credit_entries', ['id' => $entry->id, 'actor_id' => $user->getKey(), 'reason' => 'Owner adjustment']);
});

it('rejects balance overflow without changing the original credit history', function (): void {
    $user = User::factory()->create();
    $ledger = app(CreditLedger::class);
    $ledger->issue($user, 'maximum', CreditLedger::MAX_BALANCE, ['origin' => 'promotion', 'reference' => 'maximum'], 'Campaign');

    expect(fn () => $ledger->issue($user, 'overflow', 1, ['origin' => 'promotion', 'reference' => 'overflow'], 'Campaign'))->toThrow(InvalidArgumentException::class);

    expect($ledger->balance($user))->toBe(CreditLedger::MAX_BALANCE);
    $this->assertDatabaseCount('commercial_credit_entries', 1);
});

it('rejects overspending atomically and deduplicates successful debits at zero balance', function (): void {
    $user = User::factory()->create();
    $ledger = app(CreditLedger::class);
    $ledger->issue($user, 'promo', 2, ['origin' => 'promotion', 'reference' => 'promo'], 'Campaign');
    expect(fn () => $ledger->debit($user, 'too-much', 3, 'Hours'))->toThrow(InvalidArgumentException::class, 'Insufficient credits.');
    $entry = $ledger->debit($user, 'hours', 2, 'Hours');

    expect($ledger->debit($user, 'hours', 2, 'Hours')->id)->toBe($entry->id);
    expect(fn () => $ledger->debit($user, 'more', 1, 'Hours'))->toThrow(InvalidArgumentException::class);

    expect($ledger->balance($user))->toBe(0);
    $this->assertDatabaseCount('commercial_credit_entries', 2);
    $this->assertDatabaseCount('commercial_credit_allocations', 2);
});

it('rolls back issuance and every projection when its surrounding transaction aborts', function (): void {
    $user = User::factory()->create();
    $ledger = app(CreditLedger::class);

    expect(fn () => DB::transaction(function () use ($user, $ledger): void {
        $ledger->issue($user, 'promo', 5, ['origin' => 'promotion', 'reference' => 'promo'], 'Campaign');
        $ledger->debit($user, 'hours', 2, 'Hours');
        throw new RuntimeException('Caller aborted');
    }))->toThrow(RuntimeException::class, 'Caller aborted');

    foreach (['wallets', 'entries', 'requests', 'lots', 'lot_balances', 'allocations'] as $table) {
        $this->assertDatabaseEmpty('commercial_credit_'.$table);
    }
    expect($ledger->issue($user, 'promo', 5, ['origin' => 'promotion', 'reference' => 'promo'], 'Campaign')->balance_after)->toBe(5);
});

it('rolls back a partial debit when source projections do not cover the wallet', function (): void {
    $user = User::factory()->create();
    $ledger = app(CreditLedger::class);
    $ledger->issue($user, 'promo', 5, ['origin' => 'promotion', 'reference' => 'promo'], 'Campaign');
    DB::table('commercial_credit_lot_balances')->update(['remaining' => 2]);

    expect(fn () => $ledger->debit($user, 'hours', 4, 'Hours'))->toThrow(RuntimeException::class, 'Credit wallet and source lots do not reconcile.');

    expect($ledger->balance($user))->toBe(5);
    $this->assertDatabaseCount('commercial_credit_entries', 1);
    $this->assertDatabaseCount('commercial_credit_allocations', 1);
    $this->assertDatabaseHas('commercial_credit_lot_balances', ['remaining' => 2]);
});

it('reverses a spent purchase using only its remaining credits and records loss without touching other sources', function (): void {
    $user = User::factory()->create();
    $ledger = app(CreditLedger::class);
    $purchase = $ledger->issue($user, 'purchase', 10, ['origin' => 'one_time_purchase', 'reference' => 'capture', 'provider' => 'paypal', 'environment' => 'live', 'amount_minor' => 100, 'currency' => 'USD'], 'Confirmed payment');
    $ledger->debit($user, 'hours', 8, 'Hours');
    $ledger->issue($user, 'promo', 7, ['origin' => 'promotion', 'reference' => 'promo'], 'Campaign');
    $before = DB::table('commercial_credit_entries')->where('id', $purchase->id)->first();

    $reversal = $ledger->reverse($user, $purchase->id, 'refund', 'Confirmed refund', $user->getKey());

    expect($reversal)->toMatchObject(['delta' => -2, 'loss_delta' => 8, 'balance_after' => 7, 'actor_id' => $user->getKey()]);
    expect(DB::table('commercial_credit_entries')->where('id', $purchase->id)->first())->toEqual($before);
    expect($ledger->reverse($user, $purchase->id, 'refund', 'Confirmed refund', $user->getKey())->id)->toBe($reversal->id);
    expect($ledger->reverse($user, $purchase->id, 'refund-recovery', 'Confirmed refund', $user->getKey())->id)->toBe($reversal->id);
    expect(fn () => $ledger->debit($user, 'refund-recovery', 1, 'Hours'))->toThrow(InvalidArgumentException::class);
    $this->assertDatabaseHas('commercial_credit_lot_balances', ['remaining' => 0, 'revoked' => 10, 'loss' => 8]);
    $this->assertDatabaseCount('commercial_credit_entries', 4);
});

it('restores debits to their original sources and preserves FIFO', function (): void {
    $user = User::factory()->create();
    $ledger = app(CreditLedger::class);
    $ledger->issue($user, 'promo', 2, ['origin' => 'promotion', 'reference' => 'promo'], 'Campaign');
    $ledger->issue($user, 'grant', 5, ['origin' => 'owner_grant', 'reference' => 'grant'], 'Owner correction', $user->getKey());
    $debit = $ledger->debit($user, 'hours', 4, 'Hours');

    $reversal = $ledger->reverse($user, $debit->id, 'undo', 'Invalid charge', $user->getKey());
    $next = $ledger->debit($user, 'new-hours', 1, 'Hours');

    expect($reversal)->toMatchObject(['delta' => 4, 'loss_delta' => 0, 'balance_after' => 7]);
    expect($ledger->balance($user))->toBe(6);
    $allocation = DB::table('commercial_credit_allocations as a')->join('commercial_credit_lots as l', 'l.id', '=', 'a.lot_id')->where('a.entry_id', $next->id)->first(['l.origin']);
    expect($allocation->origin)->toBe('promotion');
    expect(fn () => $ledger->reverse($user, $reversal->id, 'undo-again', 'Reversal of reversal'))->toThrow(InvalidArgumentException::class);
});

it('never restores refunded credits when an earlier debit is reversed later', function (): void {
    $user = User::factory()->create();
    $ledger = app(CreditLedger::class);
    $issue = $ledger->issue($user, 'promo', 10, ['origin' => 'promotion', 'reference' => 'promo'], 'Campaign');
    $debit = $ledger->debit($user, 'hours', 8, 'Hours');
    $ledger->reverse($user, $issue->id, 'revoke', 'Invalid issuance');

    $reversal = $ledger->reverse($user, $debit->id, 'undo-hours', 'Invalid charge');

    expect($reversal)->toMatchObject(['delta' => 0, 'loss_delta' => -8, 'balance_after' => 0]);
    $this->assertDatabaseHas('commercial_credit_lot_balances', ['remaining' => 0, 'revoked' => 10, 'loss' => 0]);
    expect((int) DB::table('commercial_credit_entries')->sum('loss_delta'))->toBe(0);
});

it('freezes new issuance and spending using fresh suspension state while allowing financial reversals', function (): void {
    $user = User::factory()->create();
    $ledger = app(CreditLedger::class);
    $issue = $ledger->issue($user, 'promo', 5, ['origin' => 'promotion', 'reference' => 'promo'], 'Campaign');
    DB::table('users')->where('user_id', $user->getKey())->update(['suspended_at' => now()]);

    expect(fn () => $ledger->debit($user, 'hours', 1, 'Hours'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $ledger->issue($user, 'extra', 1, ['origin' => 'promotion', 'reference' => 'extra'], 'Campaign'))->toThrow(InvalidArgumentException::class);
    expect($ledger->issue($user, 'promo', 5, ['origin' => 'promotion', 'reference' => 'promo'], 'Campaign')->id)->toBe($issue->id);
    $ledger->reverse($user, $issue->id, 'refund', 'Confirmed refund');

    expect($ledger->balance($user))->toBe(0);
    $this->assertDatabaseCount('commercial_credit_entries', 2);
});

it('blocks direct rewrites and deletion of financial history at the database boundary', function (string $table, string $action): void {
    $user = User::factory()->create();
    app(CreditLedger::class)->issue($user, 'promo', 5, ['origin' => 'promotion', 'reference' => 'promo'], 'Campaign');
    $query = DB::table('commercial_credit_'.$table);

    $column = $table === 'requests' ? 'operation_key' : 'id';
    expect(fn () => $action === 'delete' ? $query->delete() : $query->update([$column => $query->value($column)]))->toThrow(QueryException::class);

    $this->assertDatabaseCount('commercial_credit_'.$table, 1);
})->with([
    ['entries', 'update'], ['entries', 'delete'], ['lots', 'update'], ['lots', 'delete'], ['allocations', 'update'], ['allocations', 'delete'],
    ['requests', 'update'], ['requests', 'delete'],
]);

it('prevents negative wallets and invalid lot projections through direct SQL', function (): void {
    $user = User::factory()->create();
    app(CreditLedger::class)->issue($user, 'promo', 5, ['origin' => 'promotion', 'reference' => 'promo'], 'Campaign');

    expect(fn () => DB::table('commercial_credit_wallets')->update(['balance' => -1]))->toThrow(QueryException::class);
    expect(fn () => DB::table('commercial_credit_lot_balances')->update(['remaining' => -1]))->toThrow(QueryException::class);
    expect(fn () => DB::table('commercial_credit_lot_balances')->update(['remaining' => 6]))->toThrow(QueryException::class);

    expect(app(CreditLedger::class)->balance($user))->toBe(5);
});

it('retains accounting evidence when a user is deleted and refuses destructive rollback', function (): void {
    $user = User::factory()->create();
    app(CreditLedger::class)->issue($user, 'promo', 5, ['origin' => 'promotion', 'reference' => 'promo'], 'Campaign');

    $user->delete();
    $migration = require database_path('migrations/2026_12_16_194528_create_commercial_credit_ledger.php');
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'Preserve credit history with a forward migration.');

    $this->assertDatabaseCount('commercial_credit_entries', 1);
    $this->assertDatabaseCount('commercial_credit_lots', 1);
});

it('reconciles every wallet and source projection from immutable entries after mixed corrections', function (): void {
    $user = User::factory()->create();
    $ledger = app(CreditLedger::class);
    $first = $ledger->issue($user, 'first', 5, ['origin' => 'promotion', 'reference' => 'first'], 'Campaign');
    $ledger->issue($user, 'second', 8, ['origin' => 'owner_grant', 'reference' => 'second'], 'Owner grant', $user->getKey());
    $debit = $ledger->debit($user, 'hours', 7, 'Hours');
    $ledger->reverse($user, $first->id, 'revoke', 'Correction');
    $ledger->reverse($user, $debit->id, 'undo', 'Correct charge');
    $ledger->debit($user, 'more', 3, 'Hours');

    expect($ledger->balance($user))->toBe(5);
    expect((int) DB::table('commercial_credit_entries')->sum('delta'))->toBe(5);
    expect((int) DB::table('commercial_credit_lot_balances')->sum('remaining'))->toBe(5);
    foreach (DB::table('commercial_credit_lot_balances')->get() as $balance) {
        $allocations = DB::table('commercial_credit_allocations')->where('lot_id', $balance->lot_id);
        expect((int) $allocations->sum('delta'))->toBe((int) $balance->remaining);
        expect((int) $allocations->sum('revoked_delta'))->toBe((int) $balance->revoked);
        expect((int) $allocations->sum('loss_delta'))->toBe((int) $balance->loss);
    }
});
