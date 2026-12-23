<?php

namespace App\Domain\Commercial\Billing;

use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\CreditLedger;
use App\Domain\Commercial\Payments\PayPalProvider;
use App\Domain\Commercial\Payments\StripeProvider;
use App\Domain\Commercial\RecurringSubscriptions;
use App\Jobs\ReconcileCommercialFinance;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

final class Reconciliation
{
    public function __construct(private readonly CommercialAccounts $accounts, private readonly CreditLedger $ledger,
        private readonly RecurringSubscriptions $subscriptions, private readonly Invoices $invoices,
        private readonly Disputes $disputes, private readonly Refunds $refunds,
        private readonly StripeProvider $stripe, private readonly PayPalProvider $paypal, private readonly Taxes $taxes) {}

    public function purchase(string $id): void
    {
        $purchase = DB::table('commercial_credit_purchases')->where('id', $id)->first();
        $user = $purchase ? User::find($purchase->user_id) : null;
        if (! $user) {
            return;
        }
        $receipt = json_decode($purchase->receipt ?? 'null', true, flags: JSON_THROW_ON_ERROR);
        $attempt = DB::table('commercial_payment_attempts')->where('purchase_id', $id)->whereNotNull('remote_id')->orderByDesc('number')->first();
        $checkout = DB::table('commercial_payment_checkouts')->where('purchase_id', $id)->where('kind', 'one_time')->whereNotNull('remote_id')->first();
        $discovered = DB::table('commercial_provider_transactions')->where('purchase_id', $id)->orderBy('created_at')->first();
        $source = $receipt ? (object) ['provider' => $receipt['provider'], 'environment' => $receipt['environment'], 'remote_id' => $receipt['reference']]
            : ($discovered ? (object) ['provider' => $discovered->provider, 'environment' => $discovered->environment, 'remote_id' => $discovered->reference] : ($attempt ?? $checkout));
        if (! $source) {
            return;
        }
        $adapter = $source->provider === 'stripe' ? $this->stripe : $this->paypal;
        try {
            $evidence = $adapter->inspectFinance($purchase, $source->environment, $source->remote_id, ($receipt || $discovered) ? 'payment' : ($attempt ? 'attempt' : 'checkout'));
        } catch (InvalidArgumentException $exception) {
            $this->review($id, 'provider_identity_or_money_mismatch', ['message' => $exception->getMessage()]);

            return;
        }
        if ($evidence['status'] !== 'captured') {
            if ($receipt) {
                $this->review($id, 'confirmed_payment_no_longer_captured', ['status' => $evidence['status']]);
            }

            return;
        }
        $this->accounts->locked($user, function () use ($user, $id, $evidence): void {
            $purchase = DB::table('commercial_credit_purchases')->where('id', $id)->firstOrFail();
            $receipt = $evidence['receipt'];
            $encoded = json_encode($evidence, JSON_THROW_ON_ERROR);
            $hash = hash('sha256', $id.':'.$encoded);
            DB::table('commercial_money_observations')->insertOrIgnore(['id' => (string) Str::uuid7(), 'purchase_id' => $id,
                'evidence_hash' => $hash, 'evidence' => $encoded, 'created_at' => now('UTC')]);
            $observation = DB::table('commercial_money_observations')->where('evidence_hash', $hash)->firstOrFail();
            $lost = array_sum(array_column(array_filter($evidence['disputes'], fn (array $dispute): bool => $dispute['status'] === 'buyer_won' && $dispute['currency'] === $receipt['currency']), 'amount_minor'));
            $reversed = min($receipt['amount_minor'], $receipt['provider'] === 'paypal'
                ? max($evidence['refunded_minor'], $lost) : $evidence['refunded_minor'] + $lost);
            $previous = DB::table('commercial_money_states')->where('purchase_id', $id)->first();
            DB::table('commercial_money_states')->updateOrInsert(['purchase_id' => $id], [
                'observation_id' => $observation->id, 'provider' => $receipt['provider'], 'environment' => $receipt['environment'],
                'reference' => $receipt['reference'], 'status' => $reversed >= $receipt['amount_minor'] ? 'reversed' : 'captured',
                'currency' => $receipt['currency'], 'amount_minor' => $receipt['amount_minor'], 'refunded_minor' => $evidence['refunded_minor'],
                'reversed_minor' => $reversed, 'fee_minor' => $evidence['fee_minor'], 'fee_currency' => $evidence['fee_currency'], 'checked_at' => now('UTC'),
            ]);
            $this->disputes->apply($user, $purchase, $receipt, $evidence['disputes']);
            foreach ($evidence['disputes'] as $dispute) {
                if ($dispute['currency'] !== $receipt['currency'] || ($dispute['provider_status'] === 'RESOLVED' && $dispute['status'] === 'active')) {
                    $this->review($id, 'dispute_resolution_requires_review', ['observation_id' => $observation->id, 'dispute' => $dispute]);
                }
            }
            if ($previous && (int) $previous->reversed_minor > $reversed) {
                $this->review($id, 'provider_reversal_decreased', ['observation_id' => $observation->id]);
            }
            if ((int) ($purchase->total_minor ?? $purchase->amount_minor) !== $receipt['amount_minor'] || $purchase->currency !== $receipt['currency']) {
                $this->review($id, 'captured_amount_or_currency_mismatch', ['observation_id' => $observation->id,
                    'expected_minor' => $purchase->total_minor ?? $purchase->amount_minor, 'provider_minor' => $receipt['amount_minor'], 'provider_currency' => $receipt['currency']]);
                if ($user->fresh()->commercial_closed_at && DB::table('commercial_disputes')->where('user_id', $user->getKey())->where('status', 'buyer_won')->exists()) {
                    $this->refunds->request($id, 'dispute_loss', 'Refund remaining eligible payment after customer-win closure', null, 'closure:'.$id);
                }

                return;
            }
            if ($purchase->status !== 'confirmed') {
                try {
                    $this->taxes->verifyCountry($purchase, $evidence['country'] ?? '', $receipt['environment']);
                } catch (InvalidArgumentException $exception) {
                    $this->review($id, 'provider_tax_country_mismatch', ['observation_id' => $observation->id]);

                    return;
                }
            }
            $purchase = $this->subscriptions->recoverPayment($user, $id, $receipt);
            $this->invoices->issue($purchase);
            // Only a fresh, validated capture can clear these transient discrepancies.
            DB::table('commercial_finance_reviews')->where('purchase_id', $id)->whereNull('resolved_at')
                ->whereIn('reason', ['captured_amount_or_currency_mismatch', 'confirmed_payment_no_longer_captured'])
                ->update(['resolution' => 'Automatically verified capture '.$observation->id, 'resolved_at' => now('UTC'), 'updated_at' => now('UTC')]);
            if ($reversed > 0 && $receipt['amount_minor'] > 0) {
                $quantity = (int) bcdiv(bcadd(bcmul((string) $purchase->credits, (string) $reversed, 0), (string) ($receipt['amount_minor'] - 1), 0), (string) $receipt['amount_minor'], 0);
                $this->ledger->revokePurchase($user, $purchase->credit_entry_id, $quantity, 'provider-reversal:'.$id.':'.$quantity);
                $this->invoices->reverse($purchase, $reversed, 'Verified provider refund or customer-win dispute');
            }
            foreach ($evidence['refunds'] as $refund) {
                if (is_string($refund['request_id'] ?? null) && Str::isUuid($refund['request_id'])) {
                    DB::table('commercial_refund_requests')->where('id', $refund['request_id'])->where('purchase_id', $id)
                        ->where('amount_minor', $refund['amount_minor'])->whereNull('remote_id')->update(['remote_id' => $refund['reference']]);
                }
                DB::table('commercial_refund_requests')->where('purchase_id', $id)->where('remote_id', $refund['reference'])
                    ->update(['status' => match ($refund['status']) {
                        'succeeded' => 'completed', 'failed', 'cancelled', 'canceled' => 'failed', default => 'pending',
                    }, 'updated_at' => now('UTC')]);
            }
            if ($user->fresh()->commercial_closed_at && DB::table('commercial_disputes')->where('user_id', $user->getKey())->where('status', 'buyer_won')->exists()) {
                $this->refunds->request($id, 'dispute_loss', 'Refund remaining eligible payment after customer-win closure', null, 'closure:'.$id);
            }
        });
    }

    /** Only authenticated provider webhooks call this method. Fresh reads decide the outcome. */
    public function wake(string $provider, string $environment, array $event): void
    {
        $resource = $provider === 'stripe' ? ($event['data']['object'] ?? []) : ($event['resource'] ?? []);
        $references = array_filter([$resource['payment_intent'] ?? null, $resource['id'] ?? null,
            $resource['supplementary_data']['related_ids']['capture_id'] ?? null]);
        foreach ($resource['disputed_transactions'] ?? [] as $transaction) {
            $references[] = $transaction['seller_transaction_id'] ?? '';
        }
        $ids = DB::table('commercial_money_states')->where('provider', $provider)->where('environment', $environment)->whereIn('reference', $references)->pluck('purchase_id')->all();
        foreach ($references as $reference) {
            if (! is_string($reference)) {
                continue;
            }
            $hash = hash('sha256', json_encode([$provider, $environment, $reference], JSON_THROW_ON_ERROR));
            $found = DB::table('commercial_credit_purchases')->where('payment_hash', $hash)->value('id');
            if ($found) {
                $ids[] = $found;
            }
        }
        $metadataId = $resource['metadata']['purchase_id'] ?? $resource['custom_id'] ?? null;
        if (is_string($metadataId) && Str::isUuid($metadataId) && DB::table('commercial_credit_purchases')->where('id', $metadataId)->exists()) {
            $ids[] = $metadataId;
        }
        foreach (array_unique($ids) as $id) {
            if (str_contains(strtolower($event['type'] ?? $event['event_type'] ?? ''), 'dispute')) {
                $this->purchase($id);
            } else {
                ReconcileCommercialFinance::dispatch('purchase', $id);
            }
        }
        if ($ids === [] && str_contains(strtolower($event['type'] ?? $event['event_type'] ?? ''), 'dispute')) {
            $this->review(null, 'unmatched_provider_dispute', ['provider' => $provider, 'environment' => $environment, 'event_id' => $event['id']]);
        }
    }

    public function dispatch(bool $full): int
    {
        $count = 0;
        DB::table('commercial_credit_purchases')->when(! $full, fn ($query) => $query->where(function ($query): void {
            $query->where('created_at', '>=', now('UTC')->subDays(2))->orWhere('status', '!=', 'confirmed')
                ->orWhereIn('id', DB::table('commercial_disputes')->where('status', 'active')->select('purchase_id'))
                ->orWhereIn('user_id', DB::table('users')->whereNotNull('commercial_closed_at')->select('user_id'));
        }))->orderBy('id')->chunkById(100, function ($rows) use (&$count): void {
            foreach ($rows as $row) {
                ReconcileCommercialFinance::dispatch('purchase', $row->id);
                $count++;
            }
        });
        DB::table('commercial_refund_requests')->whereIn('status', ['prepared', 'pending'])->orderBy('id')->chunkById(100, function ($rows): void {
            foreach ($rows as $row) {
                ReconcileCommercialFinance::dispatch('refund', $row->id);
            }
        });
        $this->scheduleScans($full);

        return $count;
    }

    private function scheduleScans(bool $full): void
    {
        $earliest = DB::table('commercial_credit_purchases')->min('created_at');
        if (! $earliest) {
            return;
        }
        $now = CarbonImmutable::now('UTC')->startOfHour();
        foreach (DB::table('commercial_payment_providers')->get(['provider', 'environment']) as $provider) {
            $from = $full ? CarbonImmutable::parse($earliest, 'UTC')->startOfDay() : $now->subDays(2);
            if ($provider->provider === 'paypal' && $from->lt($now->subYears(3))) {
                $this->review(null, 'paypal_reporting_retention_boundary', ['earliest_local_purchase' => $earliest]);
                $from = $now->subYears(3)->addDay();
            }
            while ($from->lt($now)) {
                $to = $from->addDays(30)->min($now);
                $id = hash('sha256', $provider->provider.':'.$provider->environment.':'.$from->toIso8601ZuluString().':'.$to->toIso8601ZuluString());
                DB::table('commercial_finance_scans')->insertOrIgnore(['id' => $id, 'provider' => $provider->provider, 'environment' => $provider->environment,
                    'starts_at' => $from, 'ends_at' => $to, 'status' => 'pending', 'updated_at' => now('UTC')]);
                // Daily comprehensive scans reread old transactions for subsequent provider changes.
                if ($full) {
                    DB::table('commercial_finance_scans')->where('id', $id)->where('status', 'completed')->update(['status' => 'pending', 'cursor' => null]);
                }
                $from = $to;
            }
        }
        DB::table('commercial_finance_scans')->where('status', 'pending')->orderBy('id')->chunkById(100, function ($rows): void {
            foreach ($rows as $row) {
                ReconcileCommercialFinance::dispatch('scan', $row->id);
            }
        });
    }

    public function scan(string $id): void
    {
        $scan = DB::table('commercial_finance_scans')->where('id', $id)->firstOrFail();
        if ($scan->status !== 'pending') {
            return;
        }
        $adapter = $scan->provider === 'stripe' ? $this->stripe : $this->paypal;
        $page = $adapter->transactions($scan->environment, $scan->starts_at, $scan->ends_at, $scan->cursor);
        DB::transaction(function () use ($id, $scan, $page): void {
            $current = DB::table('commercial_finance_scans')->where('id', $id)->lockForUpdate()->firstOrFail();
            if ($current->cursor !== $scan->cursor || $current->status !== 'pending') {
                return;
            }
            foreach ($page['items'] as $item) {
                $purchaseId = $item['purchase_id'];
                if ((! is_string($purchaseId) || ! Str::isUuid($purchaseId)) && isset($item['invoice_id'])) {
                    $purchaseId = DB::table('commercial_payment_attempts')->where('id', $item['invoice_id'])->where('provider', $scan->provider)->where('environment', $scan->environment)->value('purchase_id')
                        ?? DB::table('commercial_payment_checkouts')->where('id', $item['invoice_id'])->where('provider', $scan->provider)->where('environment', $scan->environment)->value('purchase_id');
                }
                $purchase = is_string($purchaseId) && Str::isUuid($purchaseId) ? DB::table('commercial_credit_purchases')->where('id', $purchaseId)->first() : null;
                $key = hash('sha256', $scan->provider.':'.$scan->environment.':'.$item['reference']);
                DB::table('commercial_provider_transactions')->insertOrIgnore(['id' => $key, 'provider' => $scan->provider, 'environment' => $scan->environment,
                    'reference' => $item['reference'], 'purchase_id' => $purchase?->id, 'evidence' => json_encode($item, JSON_THROW_ON_ERROR), 'created_at' => now('UTC')]);
                if (! $purchase || (isset($item['user_id']) && $item['user_id'] !== $purchase->user_id)) {
                    $this->review($purchase?->id, 'unmatched_provider_capture', ['transaction_id' => $key]);

                    continue;
                }
                $receipt = json_decode($purchase->receipt ?? 'null', true);
                if ($receipt && ($receipt['reference'] !== $item['reference'] || $receipt['provider'] !== $scan->provider || $receipt['environment'] !== $scan->environment)) {
                    $this->review($purchase->id, 'multiple_provider_captures', ['transaction_id' => $key]);

                    continue;
                }
                ReconcileCommercialFinance::dispatch('purchase', $purchase->id);
            }
            if ($page['next'] !== null && $page['next'] === $scan->cursor) {
                throw new InvalidArgumentException('Provider returned a non-advancing cursor.');
            }
            DB::table('commercial_finance_scans')->where('id', $id)->update(['cursor' => $page['next'],
                'status' => $page['next'] === null ? 'completed' : 'pending', 'updated_at' => now('UTC')]);
            if ($page['next'] !== null) {
                ReconcileCommercialFinance::dispatch('scan', $id, $page['next']);
            }
        });
    }

    public function review(?string $purchaseId, string $reason, array $evidence): void
    {
        $encoded = json_encode($evidence, JSON_THROW_ON_ERROR);
        $id = hash('sha256', $purchaseId.':'.$reason.':'.$encoded);
        DB::table('commercial_finance_reviews')->where('id', $id)->where('resolution', 'like', 'Automatically verified capture %')
            ->whereNull('actor_id')->update(['resolved_at' => null, 'resolution' => null, 'updated_at' => now('UTC')]);
        DB::table('commercial_finance_reviews')->insertOrIgnore(['id' => $id, 'purchase_id' => $purchaseId, 'reason' => $reason,
            'evidence' => $encoded, 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
    }
}
