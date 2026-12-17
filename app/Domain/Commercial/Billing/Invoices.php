<?php

namespace App\Domain\Commercial\Billing;

use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\CreditLedger;
use App\Models\User;
use App\Notifications\CommercialInvoice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final class Invoices
{
    public function __construct(private readonly CommercialAccounts $accounts, private readonly CreditLedger $ledger) {}

    public function issue(object $purchase): object
    {
        $user = User::findOrFail($purchase->user_id);

        return $this->accounts->locked($user, function () use ($user, $purchase): object {
            if ($existing = DB::table('commercial_documents')->where('purpose_key', 'purchase:'.$purchase->id)->first()) {
                return $existing;
            }
            if ($purchase->status !== 'confirmed' || ! $purchase->receipt) {
                throw new InvalidArgumentException('Only a verified sale creates an invoice.');
            }
            $receipt = json_decode($purchase->receipt, true, flags: JSON_THROW_ON_ERROR);
            $snapshot = json_decode($purchase->tax_snapshot ?? 'null', true, flags: JSON_THROW_ON_ERROR);
            if (! $snapshot) {
                $snapshot = ['issuer' => ['name' => 'OKay Inc.'], 'buyer' => ['name' => $user->name, 'email' => $user->email],
                    'subtotal_minor' => (int) $receipt['amount_minor'], 'tax_minor' => 0, 'total_minor' => (int) $receipt['amount_minor'],
                    'taxes' => [], 'legacy' => 'COM5 payment: historical tax and address evidence unavailable'];
            }
            $snapshot += ['package' => DB::table('commercial_credit_prices')->where('id', $purchase->price_id)->value('package_slug'),
                'credits' => (int) $purchase->credits, 'price_id' => $purchase->price_id, 'receipt' => $receipt,
                'balance' => $this->ledger->balance($user)];

            return $this->append($purchase, 'invoice', 'purchase:'.$purchase->id, $snapshot, $receipt['environment']);
        });
    }

    /** Cumulative provider reversals prevent duplicate notes for webhook/reconciliation overlap. */
    public function reverse(object $purchase, int $cumulative, string $reason): ?object
    {
        $user = User::findOrFail($purchase->user_id);

        return $this->accounts->locked($user, function () use ($user, $purchase, $cumulative, $reason): ?object {
            $this->issue($purchase);
            $invoice = DB::table('commercial_documents')->where('purchase_id', $purchase->id)->where('kind', 'invoice')->orderByDesc('id')->firstOrFail();
            $previous = (int) DB::table('commercial_documents')->where('purchase_id', $purchase->id)->where('kind', 'credit_note')
                ->where('purpose_key', 'like', 'refund:%')->sum('total_minor');
            $cumulative = min($cumulative, (int) $invoice->total_minor);
            if ($cumulative <= $previous) {
                return null;
            }
            $snapshot = json_decode($invoice->snapshot, true, flags: JSON_THROW_ON_ERROR);
            $taxBefore = intdiv($previous * (int) $invoice->tax_minor, max(1, (int) $invoice->total_minor));
            $taxAfter = intdiv($cumulative * (int) $invoice->tax_minor, max(1, (int) $invoice->total_minor));
            $snapshot['total_minor'] = $cumulative - $previous;
            $snapshot['tax_minor'] = $taxAfter - $taxBefore;
            $snapshot['subtotal_minor'] = $snapshot['total_minor'] - $snapshot['tax_minor'];
            $taxes = [];
            foreach ($snapshot['taxes'] ?? [] as $tax) {
                $taxes[] = [...$tax, 'amount_minor' => intdiv($cumulative * $tax['amount_minor'], max(1, (int) $invoice->total_minor))
                    - intdiv($previous * $tax['amount_minor'], max(1, (int) $invoice->total_minor))];
            }
            if ($taxes !== []) {
                $last = array_key_last($taxes);
                $taxes[$last]['amount_minor'] += $snapshot['tax_minor'] - array_sum(array_column($taxes, 'amount_minor'));
            }
            $snapshot['taxes'] = $taxes;
            $snapshot['balance'] = $this->ledger->balance($user);
            $snapshot['reason'] = $reason;
            $snapshot['original_number'] = $invoice->number;

            return $this->append($purchase, 'credit_note', 'refund:'.$purchase->id.':'.$cumulative, $snapshot, $invoice->environment, $invoice->id);
        });
    }

    /** Correct identity only through a cancelling note and replacement, preserving financial totals. */
    public function correct(string $documentId, array $buyer, string $reason, string $actor): object
    {
        $original = DB::table('commercial_documents')->where('id', $documentId)->where('kind', 'invoice')->firstOrFail();
        $purchase = DB::table('commercial_credit_purchases')->where('id', $original->purchase_id)->firstOrFail();
        $user = User::findOrFail($purchase->user_id);

        return $this->accounts->locked($user, function () use ($original, $purchase, $buyer, $reason, $actor, $user): object {
            if (DB::table('commercial_documents')->where('original_id', $original->id)->exists()) {
                throw new InvalidArgumentException('This document has already been credited or replaced.');
            }
            $snapshot = json_decode($original->snapshot, true, flags: JSON_THROW_ON_ERROR);
            foreach (['country', 'province'] as $field) {
                if (isset($snapshot['buyer'][$field]) && ($buyer[$field] ?? null) !== $snapshot['buyer'][$field]) {
                    throw new InvalidArgumentException('A changed tax jurisdiction requires a financial review, not an identity-only correction.');
                }
            }
            $snapshot['reason'] = $reason;
            $snapshot['original_number'] = $original->number;
            $this->append($purchase, 'credit_note', 'correction-note:'.$original->id, $snapshot, $original->environment, $original->id);
            $snapshot['buyer'] = $buyer;
            $result = $this->append($purchase, 'invoice', 'correction-invoice:'.$original->id, $snapshot, $original->environment, $original->id);
            $this->accounts->event($user, 'invoice.corrected', ['original_id' => $original->id, 'replacement_id' => $result->id, 'reason' => $reason], $actor);

            return $result;
        });
    }

    private function append(object $purchase, string $kind, string $key, array $snapshot, string $environment, ?string $originalId = null): object
    {
        $year = now('UTC')->year;
        $sequenceKey = $environment.':'.$kind.':'.$year;
        DB::table('commercial_document_sequences')->insertOrIgnore(['id' => $sequenceKey, 'last_number' => 0]);
        $sequence = DB::table('commercial_document_sequences')->where('id', $sequenceKey)->lockForUpdate()->firstOrFail();
        $next = (int) $sequence->last_number + 1;
        DB::table('commercial_document_sequences')->where('id', $sequenceKey)->update(['last_number' => $next]);
        $number = ($environment === 'sandbox' ? 'TEST-' : '').($kind === 'invoice' ? 'INV-' : 'CN-').$year.'-'.str_pad((string) $next, 6, '0', STR_PAD_LEFT);
        $encoded = json_encode($snapshot, JSON_THROW_ON_ERROR);
        $id = (string) Str::uuid7();
        DB::table('commercial_documents')->insert(['id' => $id, 'user_id' => $purchase->user_id, 'purchase_id' => $purchase->id,
            'original_id' => $originalId, 'number' => $number, 'kind' => $kind, 'environment' => $environment, 'purpose_key' => $key,
            'currency' => $purchase->currency, 'subtotal_minor' => $snapshot['subtotal_minor'], 'tax_minor' => $snapshot['tax_minor'],
            'total_minor' => $snapshot['total_minor'], 'snapshot' => $encoded, 'snapshot_hash' => hash('sha256', $encoded), 'created_at' => now('UTC')]);
        DB::afterCommit(function () use ($purchase, $id): void {
            try {
                User::find($purchase->user_id)?->notify(new CommercialInvoice($id));
            } catch (Throwable $exception) {
                report($exception);
            }
        });

        return DB::table('commercial_documents')->where('id', $id)->firstOrFail();
    }
}
