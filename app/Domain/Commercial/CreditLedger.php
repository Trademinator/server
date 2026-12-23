<?php

namespace App\Domain\Commercial;

use App\Models\User;
use App\Notifications\CommercialNotice;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Internal financial boundary. Callers must verify payments / authorize grants first.
 * Only balances are mutable projections; entries, lots and allocations are append-only.
 */
final class CreditLedger
{
    public const int MAX_BALANCE = 9007199254740991;

    public const array ORIGINS = [
        'promotion' => 1, 'owner_grant' => 2, 'compensation' => 3,
        'recurring_purchase' => 4, 'one_time_purchase' => 5,
    ];

    public function balance(User $user): int
    {
        return (int) (DB::table('commercial_credit_wallets')->where('user_id', $user->getKey())->value('balance') ?? 0);
    }

    public function wallet(User $user): object
    {
        return DB::table('commercial_credit_wallets')->where('user_id', $user->getKey())->first()
            ?? $this->locked($user, static fn (object $wallet): object => $wallet);
    }

    /**
     * Source reference must identify one issuance, e.g. payment capture or redemption UUID.
     * Purchase amount is an immutable acquisition-price snapshot in currency minor units.
     * No provider response bodies, credentials, expiry, or transfer destinations are accepted.
     *
     * @param  array{origin: string, reference: string, provider?: string, environment?: string, amount_minor?: int, currency?: string, acquired_at?: string}  $source
     */
    public function issue(User $user, string $operationKey, mixed $quantity, array $source, string $reason, ?string $actorId = null, bool $recoverVerifiedPayment = false): object
    {
        $this->quantity($quantity);
        $source = $this->source($source);
        if ($source['origin'] === 'owner_grant' && $actorId === null) {
            throw new InvalidArgumentException('Owner credits require an audit actor.');
        }
        $request = $this->request($user, 'issue', $operationKey, $quantity, $source, $reason, $actorId);
        $purchase = in_array($source['origin'], ['recurring_purchase', 'one_time_purchase'], true);
        $sourceHash = $this->hash([$purchase ? 'purchase' : $source['origin'], $source['provider'], $source['environment'], $source['reference']]);

        if ($recoverVerifiedPayment && ! $purchase) {
            throw new InvalidArgumentException('Only verified payments may be recovered into a frozen wallet.');
        }

        return $this->locked($user, function (object $wallet, object $person) use ($user, $operationKey, $quantity, $source, $sourceHash, $request, $reason, $actorId, $recoverVerifiedPayment): object {
            if ($entry = $this->replay($operationKey, $request)) {
                return $entry;
            }
            $lot = DB::table('commercial_credit_lots')->where('source_hash', $sourceHash)->lockForUpdate()->first();
            if ($lot) {
                $entry = $this->sameRequest(DB::table('commercial_credit_entries')->where('id', $lot->entry_id)->lockForUpdate()->firstOrFail(), $request);
                $this->registerRequest($operationKey, $entry);

                return $entry;
            }
            if (! $recoverVerifiedPayment) {
                $this->active($person);
            }
            if ($quantity > self::MAX_BALANCE - (int) $wallet->balance) {
                throw new InvalidArgumentException('Credit balance exceeds the exact integer limit.');
            }
            $entry = $this->append($wallet, 'issue', $operationKey, $request, $quantity, $quantity, 0, $reason, $actorId);
            $lotId = (string) Str::uuid7();
            DB::table('commercial_credit_lots')->insert([
                'id' => $lotId, 'user_id' => $user->getKey(), 'entry_id' => $entry->id,
                'origin' => $source['origin'], 'priority' => self::ORIGINS[$source['origin']],
                'source_reference' => $source['reference'], 'source_hash' => $sourceHash,
                'provider' => $source['provider'], 'environment' => $source['environment'],
                'quantity' => $quantity, 'amount_minor' => $source['amount_minor'], 'currency' => $source['currency'],
                'acquired_at' => $source['acquired_at'] ?? $entry->created_at, 'created_at' => $entry->created_at,
            ]);
            DB::table('commercial_credit_lot_balances')->insert(['lot_id' => $lotId, 'remaining' => $quantity, 'revoked' => 0, 'loss' => 0]);
            $this->allocation($entry, $lotId, $quantity);
            if (in_array($source['origin'], ['compensation', 'owner_grant'], true)) {
                $category = $source['origin'] === 'compensation' ? 'compensation' : 'grants';
                DB::afterCommit(function () use ($category, $user, $quantity) {
                    try {
                        if (DB::table('commercial_notice_preferences')->where('user_id', $user->getKey())->value($category)) {
                            CommercialNotice::sendSafely($user, $category === 'grants' ? 'Credit grant' : 'Outage compensation',
                                "Credits added to your wallet: $quantity.");
                        }
                    } catch (\Throwable $error) {
                        report($error);
                    }
                });
            }

            return $entry;
        });
    }

    public function debit(User $user, string $operationKey, mixed $quantity, string $reason, ?string $actorId = null): object
    {
        return $this->consume($user, $operationKey, $quantity, $reason, $actorId, false);
    }

    public function forfeit(User $user, string $actor): object
    {
        if (! DB::table('commercial_closures')->where('user_id', $user->getKey())->exists()) {
            throw new InvalidArgumentException('Permanent closure required.');
        }

        return $this->consume($user, 'forfeit:'.$user->getKey(), $this->balance($user), 'Account closure forfeiture', $actor, true);
    }

    private function consume(User $user, string $operationKey, mixed $quantity, string $reason, ?string $actorId, bool $closure): object
    {
        $this->quantity($quantity);
        $request = $this->request($user, 'debit', $operationKey, $quantity, [], $reason, $actorId);

        return $this->locked($user, function (object $wallet, object $person) use ($user, $operationKey, $quantity, $request, $reason, $actorId, $closure): object {
            if ($entry = $this->replay($operationKey, $request)) {
                return $entry;
            }
            if (! $closure) {
                if (Emergency::frozen($user->getKey())) {
                    throw new InvalidArgumentException('Credits are frozen.');
                }
                $this->active($person);
            }
            if ((int) $wallet->balance < $quantity) {
                throw new InvalidArgumentException('Insufficient credits.');
            }
            $entry = $this->append($wallet, 'debit', $operationKey, $request, $quantity, -$quantity, 0, $reason, $actorId);
            $remaining = $quantity;
            // Bounded batches avoid loading a customer's full acquisition history.
            while ($remaining > 0) {
                $lots = $this->lots($user)->where('b.remaining', '>', 0)
                    ->orderBy('l.priority')->orderBy('l.acquired_at')->orderBy('l.id')->limit(100)->lockForUpdate()->get();
                if ($lots->isEmpty()) {
                    throw new RuntimeException('Credit wallet and source lots do not reconcile.');
                }
                foreach ($lots as $lot) {
                    $take = min($remaining, (int) $lot->remaining);
                    $this->allocation($entry, $lot->id, -$take);
                    DB::table('commercial_credit_lot_balances')->where('lot_id', $lot->id)->decrement('remaining', $take);
                    $remaining -= $take;
                    if ($remaining === 0) {
                        break;
                    }
                }
            }

            return $entry;
        });
    }

    /** Reverse one complete entry exactly once. A replacement is a separate, attributed issuance. */
    public function reverse(User $user, string $entryId, string $operationKey, string $reason, ?string $actorId = null): object
    {
        $request = $this->request($user, 'reversal', $operationKey, 0, ['entry_id' => $entryId], $reason, $actorId);

        return $this->locked($user, function (object $wallet) use ($user, $entryId, $operationKey, $request, $reason, $actorId): object {
            if ($entry = $this->replay($operationKey, $request)) {
                return $entry;
            }
            $original = DB::table('commercial_credit_entries')->where('user_id', $user->getKey())->where('id', $entryId)->lockForUpdate()->first();
            if (! $original || ! in_array($original->kind, ['issue', 'debit'], true)) {
                throw new InvalidArgumentException('Choose an original credit entry belonging to this user.');
            }
            if ($previous = DB::table('commercial_credit_entries')->where('reverses_entry_id', $entryId)->lockForUpdate()->first()) {
                $entry = $this->sameRequest($previous, $request);
                $this->registerRequest($operationKey, $entry);

                return $entry;
            }

            $effects = [];
            $delta = $loss = 0;
            $allocations = DB::table('commercial_credit_allocations')->where('entry_id', $entryId)->orderBy('lot_id')->lockForUpdate()->get();
            foreach ($allocations as $allocation) {
                $lot = $this->lots($user)->where('l.id', $allocation->lot_id)->lockForUpdate()->firstOrFail();
                if ($original->kind === 'issue') {
                    $change = -(int) $lot->remaining;
                    $revoked = (int) $lot->quantity - (int) $lot->revoked;
                    $lost = $revoked + $change;
                } else {
                    $amount = -(int) $allocation->delta;
                    $capacity = (int) $lot->quantity - (int) $lot->revoked - (int) $lot->remaining;
                    $change = min($amount, $capacity);
                    $revoked = 0;
                    // A refunded source cannot be resurrected by reversing an earlier debit.
                    $lost = -($amount - $change);
                    if (-$lost > (int) $lot->loss) {
                        throw new RuntimeException('Credit reversal loss does not reconcile.');
                    }
                }
                $effects[] = [$lot->id, $change, $revoked, $lost];
                $delta += $change;
                $loss += $lost;
            }
            if ($delta > self::MAX_BALANCE - (int) $wallet->balance) {
                throw new InvalidArgumentException('Credit balance exceeds the exact integer limit.');
            }
            $entry = $this->append($wallet, 'reversal', $operationKey, $request, (int) $original->quantity, $delta, $loss, $reason, $actorId, $entryId);
            foreach ($effects as [$lotId, $change, $revoked, $lost]) {
                $this->allocation($entry, $lotId, $change, $revoked, $lost);
                DB::table('commercial_credit_lot_balances')->where('lot_id', $lotId)->incrementEach([
                    'remaining' => $change, 'revoked' => $revoked, 'loss' => $lost,
                ]);
            }

            return $entry;
        });
    }

    /** Revoke only this purchase's credits. Consumed units become a loss, never customer debt. */
    public function revokePurchase(User $user, string $entryId, int $cumulativeQuantity, string $operationKey): ?object
    {
        $this->quantity($cumulativeQuantity);

        return $this->locked($user, function (object $wallet) use ($user, $entryId, $cumulativeQuantity, $operationKey): ?object {
            $lot = $this->lots($user)->where('l.entry_id', $entryId)->lockForUpdate()->first();
            if (! $lot || ! in_array($lot->origin, ['recurring_purchase', 'one_time_purchase'], true) || $cumulativeQuantity > (int) $lot->quantity) {
                throw new InvalidArgumentException('Invalid purchase credit recovery.');
            }
            $quantity = $cumulativeQuantity - (int) $lot->revoked;
            if ($quantity <= 0) {
                return null;
            }
            $reason = 'Verified provider refund or dispute reversal';
            $hash = $this->request($user, 'revocation', $operationKey, $cumulativeQuantity, ['entry_id' => $entryId], $reason, null);
            if ($entry = $this->replay($operationKey, $hash)) {
                return $entry;
            }
            $recovered = min($quantity, (int) $lot->remaining);
            $loss = $quantity - $recovered;
            $entry = $this->append($wallet, 'revocation', $operationKey, $hash, $quantity, -$recovered, $loss, $reason, null);
            $this->allocation($entry, $lot->id, -$recovered, $quantity, $loss);
            DB::table('commercial_credit_lot_balances')->where('lot_id', $lot->id)->incrementEach([
                'remaining' => -$recovered, 'revoked' => $quantity, 'loss' => $loss,
            ]);

            return $entry;
        });
    }

    /**
     * Serialize first use and every mutation with the same user lock as existing commercial writers.
     * Wrapping callers must use a retryable outer DB::transaction: a stale snapshot must restart in full.
     */
    private function locked(User $user, Closure $callback): mixed
    {
        return DB::transaction(function () use ($user, $callback): mixed {
            $person = DB::table('users')->where('user_id', $user->getKey())->lockForUpdate()->firstOrFail(['user_id', 'suspended_at']);
            $query = DB::table('commercial_credit_wallets')->where('user_id', $user->getKey());
            $wallet = $query->lockForUpdate()->first();
            if (! $wallet) {
                $now = now('UTC');
                $query->insert(['user_id' => $user->getKey(), 'balance' => 0, 'revision' => 0, 'created_at' => $now, 'updated_at' => $now]);
                $wallet = $query->firstOrFail();
            }

            return $callback($wallet, $person);
        }, 5);
    }

    /** Consume only the remaining sandbox units. A retry sees zero, never a second grant. */
    public function settleSandbox(User $user, bool $preserve, string $actor): int
    {
        return $this->locked($user, function (object $wallet, object $person) use ($user, $preserve, $actor): int {
            $lots = $this->lots($user)->where('l.environment', 'sandbox')->where('b.remaining', '>', 0)
                ->orderBy('l.id')->lockForUpdate()->get();
            if ($lots->isEmpty()) {
                return 0;
            }
            $this->active($person);
            $quantity = (int) $lots->sum('remaining');
            $details = $lots->pluck('remaining', 'id')->all();
            $key = 'cutover:'.$this->hash([$user->getKey(), $wallet->revision, $details]);
            $reason = $preserve ? 'Convert sandbox balance to owner grant' : 'Reset sandbox balance';
            $hash = $this->request($user, 'sandbox_reset', $key, $quantity, $details, $reason, $actor);
            $entry = $this->append($wallet, 'sandbox_reset', $key, $hash, $quantity, -$quantity, 0, $reason, $actor);
            foreach ($lots as $lot) {
                $units = (int) $lot->remaining;
                $this->allocation($entry, $lot->id, -$units, $units);
                DB::table('commercial_credit_lot_balances')->where('lot_id', $lot->id)
                    ->update(['remaining' => 0, 'revoked' => (int) $lot->revoked + $units]);
            }
            if ($preserve) {
                $this->issue($user, $key.':grant', $quantity,
                    ['origin' => 'owner_grant', 'reference' => $entry->id], $reason, $actor);
            }

            return $quantity;
        });
    }

    private function lots(User $user): Builder
    {
        return DB::table('commercial_credit_lots as l')->join('commercial_credit_lot_balances as b', 'b.lot_id', '=', 'l.id')
            ->where('l.user_id', $user->getKey())->select('l.*', 'b.remaining', 'b.revoked', 'b.loss');
    }

    private function append(object $wallet, string $kind, string $operationKey, string $request, int $quantity, int $delta, int $loss, string $reason, ?string $actorId, ?string $reverses = null): object
    {
        $balance = (int) $wallet->balance + $delta;
        if ($balance < 0) {
            throw new RuntimeException('A credit correction cannot create customer debt.');
        }
        $entry = [
            'id' => (string) Str::uuid7(), 'user_id' => $wallet->user_id, 'sequence' => (int) $wallet->revision + 1,
            'kind' => $kind, 'operation_key' => $operationKey, 'operation_hash' => hash('sha256', $operationKey), 'request_hash' => $request,
            'quantity' => $quantity, 'delta' => $delta, 'balance_after' => $balance, 'loss_delta' => $loss,
            'reverses_entry_id' => $reverses, 'actor_id' => $actorId, 'reason' => $reason,
            'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ];
        DB::table('commercial_credit_entries')->insert($entry);
        $updated = DB::table('commercial_credit_wallets')->where('user_id', $wallet->user_id)->where('revision', $wallet->revision)
            ->where('balance', $wallet->balance)->update(['balance' => $balance, 'revision' => $entry['sequence'], 'updated_at' => $entry['created_at']]);
        if ($updated !== 1) {
            throw new RuntimeException('Credit wallet changed concurrently; retry the operation.');
        }
        $this->registerRequest($operationKey, (object) $entry);

        return (object) $entry;
    }

    private function allocation(object $entry, string $lotId, int $delta, int $revoked = 0, int $loss = 0): void
    {
        DB::table('commercial_credit_allocations')->insert([
            'id' => (string) Str::uuid7(), 'entry_id' => $entry->id, 'lot_id' => $lotId,
            'delta' => $delta, 'revoked_delta' => $revoked, 'loss_delta' => $loss, 'created_at' => $entry->created_at,
        ]);
    }

    private function replay(string $key, string $request): ?object
    {
        $entry = DB::table('commercial_credit_requests as r')->join('commercial_credit_entries as e', 'e.id', '=', 'r.entry_id')
            ->where('r.operation_hash', hash('sha256', $key))->select('e.*')->lockForUpdate()->first();

        return $entry ? $this->sameRequest($entry, $request) : null;
    }

    /** Reserve alternate delivery keys too, without adding another financial entry. */
    private function registerRequest(string $key, object $entry): void
    {
        DB::table('commercial_credit_requests')->insert([
            'operation_hash' => hash('sha256', $key), 'operation_key' => $key,
            'entry_id' => $entry->id, 'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
    }

    private function sameRequest(object $entry, string $request): object
    {
        if (! hash_equals($entry->request_hash, $request)) {
            throw new InvalidArgumentException('Credit idempotency reference was already used for a different request.');
        }

        return $entry;
    }

    private function active(object $person): void
    {
        if ($person->suspended_at !== null) {
            throw new InvalidArgumentException('Credits are frozen while the account is suspended.');
        }
    }

    private function quantity(mixed $quantity): void
    {
        if (! is_int($quantity) || $quantity < 1 || $quantity > self::MAX_BALANCE) {
            throw new InvalidArgumentException('Credit quantity must be a positive exact integer.');
        }
    }

    /** @param array<string, mixed> $source */
    private function source(array $source): array
    {
        $allowed = ['origin', 'reference', 'provider', 'environment', 'amount_minor', 'currency', 'acquired_at'];
        if (array_diff(array_keys($source), $allowed) || ! isset(self::ORIGINS[$source['origin'] ?? ''])) {
            throw new InvalidArgumentException('Choose a supported credit origin and provenance fields.');
        }
        $this->text($source['reference'] ?? null, 180, 'source reference');
        $purchase = in_array($source['origin'], ['recurring_purchase', 'one_time_purchase'], true);
        $source += ['provider' => null, 'environment' => 'internal', 'amount_minor' => null, 'currency' => null, 'acquired_at' => null];
        if ($purchase) {
            if (! in_array($source['provider'], ['stripe', 'paypal'], true)
                || ! in_array($source['environment'], ['sandbox', 'live'], true)
                || ! is_int($source['amount_minor']) || $source['amount_minor'] < 0 || $source['amount_minor'] > self::MAX_BALANCE
                || ! is_string($source['currency']) || ! preg_match('/\A[A-Z]{3}\z/', $source['currency'])) {
                throw new InvalidArgumentException('Purchases require provider, mode, integer price and currency provenance.');
            }
        } elseif ($source['provider'] !== null || $source['environment'] !== 'internal' || $source['amount_minor'] !== null || $source['currency'] !== null) {
            throw new InvalidArgumentException('Non-sale credits cannot contain payment proceeds.');
        }
        if ($source['acquired_at'] !== null) {
            if (! is_string($source['acquired_at']) || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/', $source['acquired_at'])) {
                throw new InvalidArgumentException('Acquisition time must be an ISO 8601 timestamp with a timezone.');
            }
            $parsed = date_parse($source['acquired_at']);
            if ($parsed['error_count'] !== 0 || $parsed['warning_count'] !== 0) {
                throw new InvalidArgumentException('Acquisition time must be a valid calendar timestamp.');
            }
            $time = CarbonImmutable::parse($source['acquired_at'])->utc();
            if ($time->isFuture()) {
                throw new InvalidArgumentException('Credits cannot be acquired in the future.');
            }
            $source['acquired_at'] = $time->format('Y-m-d H:i:s.u');
        }
        ksort($source);

        return $source;
    }

    /** @param array<string, mixed> $details */
    private function request(User $user, string $kind, string $key, int $quantity, array $details, string $reason, ?string $actorId): string
    {
        $this->text($key, 180, 'operation key');
        $this->text($reason, 1000, 'reason');
        if ($actorId !== null && ! Str::isUuid($actorId)) {
            throw new InvalidArgumentException('Credit actor must be a user UUID.');
        }

        return $this->hash([$user->getKey(), $kind, $quantity, $details, $reason, $actorId]);
    }

    private function text(mixed $value, int $maximum, string $field): void
    {
        if (! is_string($value) || trim($value) === '' || mb_strlen($value) > $maximum) {
            throw new InvalidArgumentException('A valid credit '.$field.' is required.');
        }
    }

    /** @param array<mixed> $value */
    private function hash(array $value): string
    {
        return hash('sha256', json_encode($value, JSON_THROW_ON_ERROR));
    }
}
