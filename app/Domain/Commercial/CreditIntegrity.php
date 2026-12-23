<?php

namespace App\Domain\Commercial;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class CreditIntegrity
{
    /** Walk immutable movements in sequence. Keep only spendable lots and one page of allocations. */
    public function inspect(User $user, callable $issue, bool $repair = false): void
    {
        $id = $user->getKey();
        if ($repair && ! DB::transactionLevel()) {
            throw new RuntimeException('Repair requires a locked account.');
        }
        $wallet = DB::table('commercial_credit_wallets')->where('user_id', $id)->when($repair, fn ($q) => $q->lockForUpdate())->first();
        $running = $sequence = $total = 0;
        $active = [];
        $changes = [];
        $valid = true;
        $invalid = function ($code, $ref, $expected, $actual) use (&$valid, $issue) {
            $valid = false;
            $issue($code, $ref, $expected, $actual, 'Reconcile immutable credit history before rebuilding balances.');
        };
        $entries = DB::table('commercial_credit_entries as e')->leftJoin('commercial_credit_entries as original', 'original.id', '=', 'e.reverses_entry_id')
            ->where('e.user_id', $id)->select('e.*', 'original.user_id as original_user', 'original.kind as original_kind', 'original.quantity as original_quantity')
            ->orderBy('e.sequence');
        foreach ($entries->lazyById(200, 'e.sequence', 'sequence')->chunk(200) as $page) {
            $allocations = DB::table('commercial_credit_allocations as a')->join('commercial_credit_lots as l', 'l.id', '=', 'a.lot_id')
                ->whereIn('a.entry_id', $page->pluck('id')->all())->orderBy('l.priority')->orderBy('l.acquired_at')->orderBy('l.id')
                ->get(['a.*', 'l.user_id', 'l.entry_id as source', 'l.priority', 'l.origin', 'l.quantity', 'l.acquired_at', 'l.provider', 'l.environment', 'l.source_hash', 'l.source_reference'])->groupBy('entry_id');
            foreach ($page as $entry) {
                $sequence++;
                $running += (int) $entry->delta;
                if ($sequence !== (int) $entry->sequence || $running !== (int) $entry->balance_after) {
                    $invalid('B3', $entry->id, [$sequence, $running], [$entry->sequence, $entry->balance_after]);
                }
                if ($running < 0 || $running > CreditLedger::MAX_BALANCE) {
                    $invalid('B4', $entry->id, 'valid balance', $running);
                }
                if (hash('sha256', $entry->operation_key) !== $entry->operation_hash) {
                    $invalid('B6', $entry->id, 'unique canonical operation', 'invalid operation');
                }
                if ($entry->kind === 'reversal' && ($entry->original_user !== $id || ! in_array($entry->original_kind, ['issue', 'debit'], true) || $entry->quantity != $entry->original_quantity)) {
                    $invalid('B7', $entry->id, 'matching original', $entry->reverses_entry_id);
                }
                $parts = $allocations->get($entry->id, collect());
                if ($parts->sum('delta') != $entry->delta || $parts->sum('loss_delta') != $entry->loss_delta || ($entry->kind === 'debit' && $entry->delta != -$entry->quantity)) {
                    $invalid('B8', $entry->id, 'matching allocations', 'delta or loss mismatch');
                }
                foreach ($parts as $part) {
                    $lot = $part->lot_id;
                    if ($part->user_id !== $id || (CreditLedger::ORIGINS[$part->origin] ?? 0) != $part->priority) {
                        $invalid('B5', $entry->id, 'owned lot and source priority', $lot);
                    }
                    if ($entry->kind === 'issue') {
                        $type = in_array($part->origin, ['recurring_purchase', 'one_time_purchase'], true) ? 'purchase' : $part->origin;
                        $hash = hash('sha256', json_encode([$type, $part->provider, $part->environment, $part->source_reference], JSON_THROW_ON_ERROR));
                        if ($hash !== $part->source_hash) {
                            $invalid('B6', $lot, 'canonical source', 'invalid reference');
                        }
                    }
                    if ($entry->kind === 'issue' && ($part->source !== $entry->id || $part->quantity != $entry->quantity || $part->delta != $entry->quantity || ($part->origin === 'owner_grant' && ! $entry->actor_id))) {
                        $invalid('B10', $entry->id, 'matching authorized issuance', $lot);
                    }
                    if ($entry->kind === 'debit' && (array_key_first($active) !== $lot || $part->delta >= 0)) {
                        $invalid('B5', $entry->id, array_key_first($active), $lot);
                    }
                    $remaining = ($active[$lot]['quantity'] ?? 0) + (int) $part->delta;
                    if ($remaining < 0 || $remaining > $part->quantity) {
                        $invalid('B4', $lot, 'valid lot balance', $remaining);
                    }
                    if ($remaining > 0) {
                        $new = ! isset($active[$lot]);
                        $active[$lot] = ['quantity' => $remaining, 'key' => [(int) $part->priority, $part->acquired_at, $lot]];
                        if ($new) {
                            uasort($active, fn ($a, $b) => $a['key'] <=> $b['key']);
                        }
                    } else {
                        unset($active[$lot]);
                    }
                }
            }
        }
        $lots = DB::table('commercial_credit_lots as l')->leftJoin('commercial_credit_lot_balances as b', 'l.id', '=', 'b.lot_id')
            ->where('l.user_id', $id)->select('l.id', 'l.quantity', 'b.remaining', 'b.revoked', 'b.loss');
        foreach ($lots->lazyById(200, 'l.id', 'id')->chunk(200) as $page) {
            $sums = DB::table('commercial_credit_allocations')->whereIn('lot_id', $page->pluck('id')->all())->groupBy('lot_id')
                ->selectRaw('lot_id,SUM(delta) as remaining,SUM(revoked_delta) as revoked,SUM(loss_delta) as loss')->get()->keyBy('lot_id');
            foreach ($page as $lot) {
                $sum = $sums[$lot->id] ?? null;
                if (! $sum || min($sum->remaining, $sum->revoked, $sum->loss) < 0 || $sum->loss > $sum->revoked || $sum->remaining + $sum->revoked > $lot->quantity || $sum->remaining != ($active[$lot->id]['quantity'] ?? 0)) {
                    $invalid('B8', $lot->id, 'valid source allocations', 'inconsistent');

                    continue;
                }
                $total += (int) $sum->remaining;
                $expected = ['remaining' => (int) $sum->remaining, 'revoked' => (int) $sum->revoked, 'loss' => (int) $sum->loss];
                $actual = ['remaining' => $lot->remaining, 'revoked' => $lot->revoked, 'loss' => $lot->loss];
                if ($lot->remaining === null || $expected != $actual) {
                    $issue('B2', $lot->id, $expected, $actual, 'Rebuild from immutable allocations.');
                    if (count($changes) < 500) {
                        $changes[$lot->id] = [$expected, $actual];
                    } else {
                        $valid = false;
                    }
                }
            }
        }
        if ($total !== $running) {
            $invalid('B2', $id, $running, $total);
        }
        if (! $wallet && $sequence) {
            $invalid('B1', $id, 'wallet', 'missing');
        }
        $drift = $wallet && ((int) $wallet->balance !== $running || (int) $wallet->revision !== $sequence);
        if ($drift) {
            $issue('B1', $id, [$running, $sequence], [$wallet->balance, $wallet->revision], 'Rebuild wallet from verified entries.');
        }
        if (! $repair || ! $valid || ! $wallet || (! $drift && ! $changes)) {
            return;
        }
        foreach ($changes as $lot => [$expected,$actual]) {
            DB::table('commercial_credit_lot_balances')->updateOrInsert(['lot_id' => $lot], $expected);
            CommercialMonitor::record($id, 'rebuild_lot', $lot, compact('actual', 'expected'));
        }
        if ($drift) {
            DB::table('commercial_credit_wallets')->where('user_id', $id)->update(['balance' => $running, 'revision' => $sequence, 'updated_at' => now('UTC')]);
            CommercialMonitor::record($id, 'rebuild_wallet', $id, ['before' => [$wallet->balance, $wallet->revision], 'after' => [$running, $sequence]]);
        }
        Emergency::change($id);
        DB::afterCommit(function () use ($id, $wallet, $sequence) {
            try {
                foreach ([$wallet->revision, $sequence] as $rev) {
                    Emergency::store()->forget("commercial:balance:$id:$rev");
                }
            } catch (\Throwable) {
            }
        });
    }
}
