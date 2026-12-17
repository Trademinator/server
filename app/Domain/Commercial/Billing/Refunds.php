<?php

namespace App\Domain\Commercial\Billing;

use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\Payments\PayPalProvider;
use App\Domain\Commercial\Payments\StripeProvider;
use App\Jobs\ReconcileCommercialFinance;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class Refunds
{
    public function __construct(private readonly CommercialAccounts $accounts, private readonly StripeProvider $stripe, private readonly PayPalProvider $paypal) {}

    /** A full remaining refund for an approved exception; never an automatic recovery charge. */
    public function request(string $purchaseId, string $reason, string $details, ?string $actor, string $key): ?object
    {
        if (! in_array($reason, ['duplicate', 'fraudulent', 'dispute_loss'], true) || trim($details) === '' || mb_strlen($details) > 1000) {
            throw new InvalidArgumentException('Refunds require a duplicate-billing, fraud or customer-win closure reason.');
        }
        if ($reason !== 'dispute_loss' && $actor === null) {
            throw new InvalidArgumentException('An owner audit actor is required.');
        }
        $purchase = DB::table('commercial_credit_purchases')->where('id', $purchaseId)->firstOrFail();
        $user = User::findOrFail($purchase->user_id);

        return $this->accounts->locked($user, function () use ($purchase, $reason, $details, $actor, $key, $user): ?object {
            $existing = DB::table('commercial_refund_requests')->where('operation_key', $key)->first();
            if ($existing) {
                if ($existing->purchase_id !== $purchase->id || $existing->reason !== $reason || $existing->details !== $details || $existing->actor_id !== $actor) {
                    throw new InvalidArgumentException('Refund request key was already used.');
                }

                return $existing;
            }
            $state = DB::table('commercial_money_states')->where('purchase_id', $purchase->id)->first();
            if (! $state || CarbonImmutable::parse($state->checked_at, 'UTC')->lt(now('UTC')->subMinutes(10))) {
                throw new InvalidArgumentException('Reconcile this payment before requesting a refund.');
            }
            if ($reason === 'dispute_loss' && (! $user->fresh()->commercial_closed_at || ! DB::table('commercial_disputes')->where('user_id', $user->getKey())->where('status', 'buyer_won')->exists())) {
                throw new InvalidArgumentException('Customer-win closure is required.');
            }
            if (DB::table('commercial_refund_requests')->where('purchase_id', $purchase->id)->whereIn('status', ['prepared', 'pending', 'review'])->exists()) {
                return null;
            }
            $observation = DB::table('commercial_money_observations')->where('id', $state->observation_id)->firstOrFail();
            $evidence = json_decode($observation->evidence, true, flags: JSON_THROW_ON_ERROR);
            if (collect($evidence['disputes'])->contains(fn (array $dispute): bool => $dispute['status'] === 'active')
                || collect($evidence['disputes'])->contains(fn (array $dispute): bool => $dispute['status'] === 'buyer_won' && ! ($dispute['refundable'] ?? false))
                || collect($evidence['refunds'])->contains(fn (array $refund): bool => ! in_array($refund['status'], ['succeeded', 'failed', 'cancelled', 'canceled'], true))) {
                return null;
            }
            $remaining = (int) $state->amount_minor - (int) $state->reversed_minor;
            if ($remaining <= 0) {
                return null;
            }
            $id = (string) Str::uuid7();
            DB::table('commercial_refund_requests')->insert(['id' => $id, 'purchase_id' => $purchase->id, 'operation_key' => $key,
                'reason' => $reason, 'details' => $details, 'actor_id' => $actor, 'amount_minor' => $remaining,
                'status' => 'prepared', 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
            $this->accounts->event($user, 'refund.requested', ['id' => $id, 'purchase_id' => $purchase->id, 'reason' => $reason, 'details' => $details], $actor);
            ReconcileCommercialFinance::dispatch('refund', $id);

            return DB::table('commercial_refund_requests')->where('id', $id)->firstOrFail();
        });
    }

    public function process(string $id): void
    {
        $request = DB::table('commercial_refund_requests')->where('id', $id)->firstOrFail();
        if (! in_array($request->status, ['prepared', 'pending'], true)) {
            return;
        }
        $purchase = DB::table('commercial_credit_purchases')->where('id', $request->purchase_id)->firstOrFail();
        $state = DB::table('commercial_money_states')->where('purchase_id', $request->purchase_id)->firstOrFail();
        $adapter = $state->provider === 'stripe' ? $this->stripe : $this->paypal;
        // Persist this boundary before any remote write so a timeout cannot reset the retry window.
        DB::table('commercial_refund_requests')->where('id', $id)->whereNull('started_at')->update(['started_at' => now('UTC')]);
        $this->accounts->locked(User::findOrFail($purchase->user_id), function () use ($id, $state, $adapter, $purchase): void {
            $request = DB::table('commercial_refund_requests')->where('id', $id)->firstOrFail();
            if (! in_array($request->status, ['prepared', 'pending'], true)) {
                return;
            }
            if (! $request->remote_id) {
                if (CarbonImmutable::parse($request->started_at, 'UTC')->addMinutes(10)->isPast()) {
                    DB::table('commercial_refund_requests')->where('id', $id)->update(['status' => 'review', 'updated_at' => now('UTC')]);
                    ReconcileCommercialFinance::dispatch('purchase', $purchase->id);

                    return;
                }
                $remote = $adapter->refund($state, $request);
                if (! is_string($remote['id'] ?? null) || ! preg_match('/^[A-Za-z0-9_-]{1,180}$/D', $remote['id'])) {
                    throw new InvalidArgumentException('Invalid provider refund reference.');
                }
                DB::table('commercial_refund_requests')->where('id', $id)->update(['remote_id' => $remote['id'], 'status' => 'pending', 'updated_at' => now('UTC')]);
            }
        });
        $request = DB::table('commercial_refund_requests')->where('id', $id)->firstOrFail();
        if (! $request->remote_id) {
            return;
        }
        $result = $adapter->inspectRefund($state, $request->remote_id);
        if ((int) $result['amount_minor'] !== (int) $request->amount_minor) {
            throw new InvalidArgumentException('Refund amount mismatch.');
        }
        $status = match ($result['status']) {
            'succeeded' => 'completed', 'failed', 'cancelled', 'canceled' => 'failed', default => 'pending',
        };
        DB::table('commercial_refund_requests')->where('id', $id)->update(['status' => $status, 'updated_at' => now('UTC')]);
        ReconcileCommercialFinance::dispatch('purchase', $purchase->id);
    }
}
