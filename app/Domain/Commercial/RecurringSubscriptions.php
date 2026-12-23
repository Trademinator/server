<?php

namespace App\Domain\Commercial;

use App\Domain\Commercial\Billing\Invoices;
use App\Domain\Commercial\Billing\Taxes;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/** Credit purchases and recurring state. Payment adapters alone may confirm a purchase. */
final class RecurringSubscriptions
{
    public function __construct(
        private readonly CommercialAccounts $accounts,
        private readonly CommercialSettings $settings,
        private readonly CreditPackages $packages,
        private readonly BillingCurrencies $currencies,
        private readonly CreditLedger $ledger,
        private readonly Taxes $taxes,
        private readonly Invoices $invoices,
    ) {}

    public function current(User $user): ?object
    {
        return DB::table('commercial_recurring_subscriptions')->where('user_id', $user->getKey())->first();
    }

    public function oneTime(User $user, string $package, string $currency): object
    {
        return $this->accounts->locked($user, function () use ($user, $package, $currency): object {
            $this->requireBuyer($user, $currency);
            $price = $this->packages->current($package);

            return $this->purchase($user, $price, $currency, 'one_time');
        });
    }

    /** Reserve the user's single recurring agreement; no credits or money move here. */
    public function start(User $user, string $package, string $currency): object
    {
        return $this->accounts->locked($user, function () use ($user, $package, $currency): object {
            $this->requireBuyer($user, $currency);
            $current = $this->current($user);
            if ($current && ! in_array($current->status, ['cancelled', 'suspended'], true)) {
                throw new InvalidArgumentException('Only one recurring subscription is allowed. Change or resume the existing subscription.');
            }
            $price = $this->packages->current($package);
            $amount = $this->packages->amount($price, $currency, 'recurring');
            $this->invalidatePurchases($user);
            DB::table('commercial_recurring_subscriptions')->updateOrInsert(['user_id' => $user->getKey()], [
                'id' => (string) Str::uuid7(), 'status' => 'pending', 'revision' => ($current?->revision ?? 0) + 1,
                'price_id' => $price->id, 'currency' => $currency, 'amount_minor' => $amount,
                'anniversary_day' => null, 'anniversary_at' => null, 'next_renewal_at' => null,
                'paused_at' => null, 'price_retained_until' => null, 'scheduled_change' => null,
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $purchase = $this->purchase($user, $price, $currency, 'initial', $this->current($user));
            $this->accounts->event($user, 'recurring.requested', ['purchase_id' => $purchase->id], $user->getKey());

            return $purchase;
        });
    }

    /** Both upgrades and downgrades apply at renewal, with no proration. */
    public function schedule(User $user, string $package): void
    {
        $this->accounts->locked($user, function () use ($user, $package): void {
            $subscription = $this->requireActive($user);
            $pending = json_decode($subscription->scheduled_change ?? 'null', true, flags: JSON_THROW_ON_ERROR);
            $currency = $pending['currency'] ?? $subscription->currency;
            $this->requireBuyer($user, $currency);
            $price = $this->packages->current($package);
            if (! $pending && $this->packages->version($subscription->price_id)->package_slug === $package) {
                return;
            }
            $this->schedulePrice($user, $subscription, $price, $currency);
        });
    }

    /** The caller must display and obtain explicit confirmation of this exact new price. */
    public function changeCurrency(User $user, string $currency, string $confirmedPriceId, int $confirmedAmount): void
    {
        $this->accounts->locked($user, function () use ($user, $currency, $confirmedPriceId, $confirmedAmount): void {
            $subscription = $this->requireActive($user);
            $this->requireBuyer($user, $currency);
            $pending = json_decode($subscription->scheduled_change ?? 'null', true, flags: JSON_THROW_ON_ERROR);
            $package = $this->packages->version($pending['price_id'] ?? $subscription->price_id)->package_slug;
            $price = $this->packages->current($package);
            if ($currency === $subscription->currency || $price->id !== $confirmedPriceId
                || $this->packages->amount($price, $currency, 'recurring') !== $confirmedAmount) {
                throw new InvalidArgumentException('Review and confirm the current recurring price in the new currency.');
            }
            $this->schedulePrice($user, $subscription, $price, $currency);
        });
    }

    private function schedulePrice(User $user, object $subscription, object $price, string $currency): void
    {
        $change = ['price_id' => $price->id, 'currency' => $currency,
            'amount_minor' => $this->packages->amount($price, $currency, 'recurring')];
        $this->invalidatePurchases($user);
        $this->save($user, ['scheduled_change' => json_encode($change, JSON_THROW_ON_ERROR),
            'price_retained_until' => null, 'revision' => $subscription->revision + 1]);
        $this->accounts->event($user, 'recurring.change_scheduled', [...$change, 'effective_at' => $subscription->next_renewal_at], $user->getKey());
    }

    public function pause(User $user): void
    {
        $this->accounts->locked($user, function () use ($user): void {
            $subscription = $this->current($user);
            if ($subscription?->status === 'paused') {
                return;
            }
            $subscription = $this->requireActive($user);
            $this->invalidatePurchases($user);
            $until = CarbonImmutable::now('UTC')->addDays((int) $this->settings->current()->paused_price_days);
            $this->save($user, ['status' => 'paused', 'paused_at' => now('UTC'), 'next_renewal_at' => null,
                'price_retained_until' => $subscription->scheduled_change ? null : $until,
                'revision' => $subscription->revision + 1]);
            $this->accounts->event($user, 'recurring.paused', ['price_retained_until' => $subscription->scheduled_change ? null : $until->toIso8601ZuluString()], $user->getKey());
        });
    }

    public function cancel(User $user, bool $silent = false): void
    {
        $this->accounts->locked($user, function () use ($user, $silent): void {
            $subscription = $this->current($user);
            if (! $subscription || $subscription->status === 'cancelled') {
                return;
            }
            $this->invalidatePurchases($user);
            $this->save($user, ['status' => 'cancelled', 'next_renewal_at' => null, 'paused_at' => null,
                'price_retained_until' => null, 'scheduled_change' => null, 'revision' => $subscription->revision + 1]);
            $this->accounts->event($user, 'recurring.cancelled', ['silent' => $silent], $user->getKey());
        });
    }

    /** A resume purchase is immediate; the new anniversary starts only after verified payment. */
    public function resume(User $user): object
    {
        return $this->accounts->locked($user, function () use ($user): object {
            $subscription = $this->current($user);
            if ($subscription?->status !== 'paused') {
                throw new InvalidArgumentException('A paused recurring subscription is required.');
            }
            $change = json_decode($subscription->scheduled_change ?? 'null', true, flags: JSON_THROW_ON_ERROR);
            $currency = $change['currency'] ?? $subscription->currency;
            $this->requireBuyer($user, $currency);
            if ($pending = $this->pendingPurchase($subscription, 'resume')) {
                return $pending;
            }
            $retained = ! $change && $subscription->price_retained_until
                && CarbonImmutable::now('UTC')->lte(CarbonImmutable::parse($subscription->price_retained_until, 'UTC'));
            $old = $this->packages->version($change['price_id'] ?? $subscription->price_id);
            $price = $retained ? $this->packages->renewable($old->id) : $this->packages->current($old->package_slug);
            $purchase = $this->purchase($user, $price, $currency, 'resume', $subscription);
            $this->accounts->event($user, 'recurring.resume_requested', ['purchase_id' => $purchase->id], $user->getKey());

            return $purchase;
        });
    }

    /** Adapter entry point for a due cycle. No overdue paused cycles are created. */
    public function renewal(User $user): object
    {
        return $this->accounts->locked($user, function () use ($user): object {
            $subscription = $this->requireActive($user);
            if (! $subscription->next_renewal_at || CarbonImmutable::parse($subscription->next_renewal_at, 'UTC')->isFuture()) {
                throw new InvalidArgumentException('The monthly renewal is not due.');
            }
            $change = json_decode($subscription->scheduled_change ?? 'null', true, flags: JSON_THROW_ON_ERROR);
            $currency = $change['currency'] ?? $subscription->currency;
            $this->requireBuyer($user, $currency);
            if ($pending = $this->pendingPurchase($subscription, 'renewal')) {
                return $pending;
            }
            $price = $this->packages->renewable($change['price_id'] ?? $subscription->price_id);

            return $this->purchase($user, $price, $currency, 'renewal', $subscription);
        });
    }

    /** COM5 decides retry timing; final failure stops billing, never wallet access. */
    public function fail(User $user, string $purchaseId, bool $final = false): void
    {
        $this->accounts->locked($user, function () use ($user, $purchaseId, $final): void {
            $purchase = $this->findPurchase($user, $purchaseId);
            if ($purchase->status !== 'pending') {
                return;
            }
            if ($final && $purchase->subscription_id) {
                $subscription = $this->current($user);
                if ($subscription?->id !== $purchase->subscription_id || (int) $subscription->revision !== (int) $purchase->subscription_revision) {
                    throw new InvalidArgumentException('This attempt belongs to an obsolete subscription state.');
                }
                $this->invalidatePurchases($user);
                $this->save($user, ['status' => 'suspended', 'next_renewal_at' => null, 'price_retained_until' => null,
                    'scheduled_change' => null, 'revision' => $subscription->revision + 1]);
            }
            $this->accounts->event($user, 'credit_purchase.failed', ['purchase_id' => $purchaseId, 'final' => $final]);
        });
    }

    /**
     * Trusted COM5 boundary: adapter authenticates provider confirmation and matches the payer.
     * Browser redirects and customer requests must never call this method.
     *
     * @param  array{provider:string,environment:string,reference:string,amount_minor:int,currency:string,occurred_at:string}  $receipt
     */
    public function confirmPayment(User $user, string $purchaseId, array $receipt): object
    {
        if (array_diff(array_keys($receipt), ['provider', 'environment', 'reference', 'amount_minor', 'currency', 'occurred_at'])
            || ! in_array($receipt['provider'] ?? null, ['stripe', 'paypal'], true)
            || ! in_array($receipt['environment'] ?? null, ['sandbox', 'live'], true)
            || ! is_string($receipt['reference'] ?? null) || ! preg_match('/^[A-Za-z0-9_.:\/-]{1,180}$/D', $receipt['reference'])
            || ! is_int($receipt['amount_minor'] ?? null) || ! is_string($receipt['currency'] ?? null)
            || ! is_string($receipt['occurred_at'] ?? null)
            || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/', $receipt['occurred_at'])) {
            throw new InvalidArgumentException('A verified payment receipt is required.');
        }
        $parsed = date_parse($receipt['occurred_at']);
        if ($parsed['error_count'] !== 0 || $parsed['warning_count'] !== 0) {
            throw new InvalidArgumentException('Payment time must be a valid calendar timestamp.');
        }
        $at = CarbonImmutable::parse($receipt['occurred_at'])->utc()->startOfSecond();
        $receipt['occurred_at'] = $at->toIso8601ZuluString();
        ksort($receipt);
        $hash = hash('sha256', json_encode([$receipt['provider'], $receipt['environment'], $receipt['reference']], JSON_THROW_ON_ERROR));

        return $this->accounts->locked($user, function () use ($user, $purchaseId, $receipt, $at, $hash): object {
            $purchase = $this->findPurchase($user, $purchaseId);
            if ($purchase->status === 'confirmed') {
                if (json_decode($purchase->receipt, true, flags: JSON_THROW_ON_ERROR) !== $receipt) {
                    throw new InvalidArgumentException('The confirmed payment cannot be changed.');
                }

                $this->invoices->issue($purchase);

                return $purchase;
            }
            if ($purchase->status !== 'pending' || $at->isFuture() || $at->lt(CarbonImmutable::parse($purchase->scheduled_for, 'UTC'))
                || $at->gt(CarbonImmutable::parse($purchase->expires_at, 'UTC'))
                || (int) ($purchase->total_minor ?? $purchase->amount_minor) !== $receipt['amount_minor'] || $purchase->currency !== $receipt['currency']
                || DB::table('commercial_credit_purchases')->where('payment_hash', $hash)->exists()) {
                throw new InvalidArgumentException('Payment does not match a pending purchase, its amount or its purchase window.');
            }
            $subscription = $purchase->subscription_id ? $this->current($user) : null;
            if ($purchase->subscription_id && (! $subscription || $subscription->id !== $purchase->subscription_id
                || (int) $subscription->revision !== (int) $purchase->subscription_revision
                || $subscription->status !== match ($purchase->kind) {
                    'initial' => 'pending', 'resume' => 'paused', default => 'active'
                })) {
                throw new InvalidArgumentException('The subscription changed after this purchase was prepared.');
            }
            $entry = $this->ledger->issue($user, 'credit-purchase:'.$purchaseId, (int) $purchase->credits, [
                'origin' => $purchase->kind === 'one_time' ? 'one_time_purchase' : 'recurring_purchase',
                'provider' => $receipt['provider'], 'environment' => $receipt['environment'], 'reference' => $receipt['reference'],
                'amount_minor' => $receipt['amount_minor'], 'currency' => $receipt['currency'], 'acquired_at' => $receipt['occurred_at'],
            ], 'Verified credit package purchase');
            DB::table('commercial_credit_purchases')->where('id', $purchaseId)->update([
                'status' => 'confirmed', 'receipt' => json_encode($receipt, JSON_THROW_ON_ERROR), 'payment_hash' => $hash,
                'credit_entry_id' => $entry->id, 'updated_at' => now('UTC'),
            ]);
            if ($subscription && ! $user->fresh()->commercial_closed_at && ! $user->fresh()->suspended_at) {
                $renewal = $purchase->kind === 'renewal';
                $anchor = $renewal ? CarbonImmutable::parse($subscription->anniversary_at, 'UTC') : $at;
                $cycle = $renewal ? CarbonImmutable::parse($purchase->scheduled_for, 'UTC') : $at;
                $this->save($user, ['status' => 'active', 'price_id' => $purchase->price_id, 'currency' => $purchase->currency,
                    'amount_minor' => $purchase->amount_minor, 'anniversary_day' => $anchor->day, 'anniversary_at' => $anchor,
                    'next_renewal_at' => $this->nextAnniversary($cycle, $anchor), 'paused_at' => null,
                    'price_retained_until' => null, 'scheduled_change' => null, 'revision' => $subscription->revision + 1]);
            }
            $this->accounts->event($user, 'credit_purchase.confirmed', ['purchase_id' => $purchaseId, 'entry_id' => $entry->id,
                'kind' => $purchase->kind, 'credits' => $purchase->credits, 'currency' => $purchase->currency, 'amount_minor' => $purchase->amount_minor]);

            $confirmed = $this->findPurchase($user, $purchaseId);
            $this->invoices->issue($confirmed);

            return $confirmed;
        });
    }

    /** Reconcile authenticated captures after suspension, cancellation or expiry without reviving the agreement. */
    public function recoverPayment(User $user, string $purchaseId, array $receipt): object
    {
        try {
            return $this->confirmPayment($user, $purchaseId, $receipt);
        } catch (InvalidArgumentException $exception) {
            return $this->accounts->locked($user, function () use ($user, $purchaseId, $receipt, $exception): object {
                $purchase = $this->findPurchase($user, $purchaseId);
                if ($purchase->status === 'confirmed' || (int) ($purchase->total_minor ?? $purchase->amount_minor) !== $receipt['amount_minor']
                    || $purchase->currency !== $receipt['currency'] || CarbonImmutable::parse($receipt['occurred_at'])->isFuture()) {
                    throw $exception;
                }
                ksort($receipt);
                $hash = hash('sha256', json_encode([$receipt['provider'], $receipt['environment'], $receipt['reference']], JSON_THROW_ON_ERROR));
                if (DB::table('commercial_credit_purchases')->where('payment_hash', $hash)->exists()) {
                    throw $exception;
                }
                $entry = $this->ledger->issue($user, 'credit-purchase:'.$purchaseId, (int) $purchase->credits, [
                    'origin' => $purchase->kind === 'one_time' ? 'one_time_purchase' : 'recurring_purchase',
                    'provider' => $receipt['provider'], 'environment' => $receipt['environment'], 'reference' => $receipt['reference'],
                    'amount_minor' => $receipt['amount_minor'], 'currency' => $receipt['currency'], 'acquired_at' => $receipt['occurred_at'],
                ], 'Verified credit package purchase', recoverVerifiedPayment: true);
                DB::table('commercial_credit_purchases')->where('id', $purchaseId)->update(['status' => 'confirmed',
                    'receipt' => json_encode($receipt, JSON_THROW_ON_ERROR), 'payment_hash' => $hash, 'credit_entry_id' => $entry->id, 'updated_at' => now('UTC')]);
                $this->accounts->event($user, 'payment.recovered', ['purchase_id' => $purchaseId, 'prior_status' => $purchase->status]);
                $purchase = $this->findPurchase($user, $purchaseId);
                $this->invoices->issue($purchase);

                return $purchase;
            });
        }
    }

    /** Restore only the unambiguous next future date of an unchanged, paid cycle. */
    public function recoverSchedule(User $user, string $id): bool
    {
        return $this->accounts->locked($user, function () use ($user, $id) {
            $current = $this->current($user);
            $person = $user->fresh();
            if (! $current || $current->id !== $id || $current->status !== 'active' || $person->suspended_at || $person->commercial_closed_at || Emergency::frozen($user->getKey())) {
                return false;
            }
            $purchase = DB::table('commercial_credit_purchases as p')->join('commercial_money_states as m', 'm.purchase_id', '=', 'p.id')
                ->where('p.subscription_id', $id)->where('p.user_id', $user->getKey())->where('p.status', 'confirmed')
                ->where('p.subscription_revision', $current->revision - 1)->where('m.status', 'captured')->where('m.reversed_minor', 0)
                ->select('p.*', 'm.reference', 'm.amount_minor as captured', 'm.currency as unit')->get();
            if ($purchase->count() !== 1) {
                return false;
            }
            $p = $purchase->first();
            $receipt = json_decode($p->receipt, true, flags: JSON_THROW_ON_ERROR);
            if (! $p->credit_entry_id || $p->reference !== $receipt['reference'] || $p->captured != ($p->total_minor ?? $p->amount_minor) || $p->unit !== $p->currency) {
                return false;
            }
            if ($p->kind === 'renewal' && (! $current->anniversary_at || ! $p->scheduled_for)) {
                return false;
            }
            $anchor = CarbonImmutable::parse($p->kind === 'renewal' ? $current->anniversary_at : $receipt['occurred_at'], 'UTC')->utc();
            $cycle = $p->kind === 'renewal' ? CarbonImmutable::parse($p->scheduled_for, 'UTC') : $anchor;
            $next = $this->nextAnniversary($cycle, $anchor);
            if (! $next->isFuture() || ($current->next_renewal_at && CarbonImmutable::parse($current->next_renewal_at, 'UTC')->gte($anchor))) {
                return false;
            }
            $this->save($user, ['anniversary_at' => $anchor, 'anniversary_day' => $anchor->day, 'next_renewal_at' => $next]);

            return true;
        });
    }

    private function nextAnniversary(CarbonImmutable $cycle, CarbonImmutable $anchor): CarbonImmutable
    {
        $next = $cycle->startOfMonth()->addMonth();

        return $next->day(min($anchor->day, $next->daysInMonth))->setTime($anchor->hour, $anchor->minute, $anchor->second);
    }

    private function requireBuyer(User $user, string $currency): void
    {
        if ($user->suspended_at !== null || ! $user->hasVerifiedEmail()) {
            throw new InvalidArgumentException('An active verified account is required.');
        }
        $this->currencies->requireEligible($user, $currency);
    }

    private function requireActive(User $user): object
    {
        $subscription = $this->current($user);
        if ($subscription?->status !== 'active') {
            throw new InvalidArgumentException('An active recurring subscription is required.');
        }

        return $subscription;
    }

    private function pendingPurchase(object $subscription, string $kind): ?object
    {
        return DB::table('commercial_credit_purchases')->where('subscription_id', $subscription->id)
            ->where('subscription_revision', $subscription->revision)->where('kind', $kind)->where('status', 'pending')
            ->where('expires_at', '>=', now('UTC'))->orderBy('id')->first();
    }

    private function purchase(User $user, object $price, string $currency, string $kind, ?object $subscription = null): object
    {
        $now = CarbonImmutable::now('UTC')->startOfSecond();
        $scheduled = $kind === 'renewal' ? CarbonImmutable::parse($subscription->next_renewal_at, 'UTC') : $now;
        $expires = $kind === 'renewal'
            ? $this->nextAnniversary($scheduled, CarbonImmutable::parse($subscription->anniversary_at, 'UTC'))->subSecond()
            : $now->addMinutes(15);
        if ($expires->lt($now)) {
            throw new InvalidArgumentException('This renewal requires payment reconciliation before another purchase.');
        }
        if ($subscription) {
            $this->invalidatePurchases($user);
        }
        $id = (string) Str::uuid7();
        $amount = $this->packages->amount($price, $currency, $kind === 'one_time' ? 'one_time' : 'recurring');
        $tax = $this->taxes->quote($user, $amount, $currency);
        DB::table('commercial_credit_purchases')->insert([
            'id' => $id, 'user_id' => $user->getKey(), 'subscription_id' => $subscription?->id,
            'subscription_revision' => $subscription?->revision, 'price_id' => $price->id,
            'credits' => $price->credits, 'currency' => $currency,
            'amount_minor' => $amount, 'total_minor' => $tax['total_minor'], 'tax_snapshot' => json_encode($tax, JSON_THROW_ON_ERROR),
            'kind' => $kind, 'status' => 'pending', 'scheduled_for' => $scheduled, 'expires_at' => $expires,
            'created_at' => $now, 'updated_at' => $now,
        ]);

        return $this->findPurchase($user, $id);
    }

    private function findPurchase(User $user, string $id): object
    {
        return DB::table('commercial_credit_purchases')->where('id', $id)->where('user_id', $user->getKey())->first()
            ?? throw new InvalidArgumentException('Unknown credit purchase.');
    }

    private function invalidatePurchases(User $user): void
    {
        DB::table('commercial_credit_purchases')->where('user_id', $user->getKey())->whereNotNull('subscription_id')
            ->where('status', 'pending')->update(['status' => 'cancelled', 'updated_at' => now('UTC')]);
        DB::table('commercial_payment_checkouts')->where('user_id', $user->getKey())->whereNotNull('subscription_id')
            ->whereIn('status', ['prepared', 'pending'])->update(['status' => 'cancelled', 'updated_at' => now('UTC')]);
    }

    /** @param array<string,mixed> $values */
    private function save(User $user, array $values): void
    {
        DB::table('commercial_recurring_subscriptions')->where('user_id', $user->getKey())->update([...$values, 'updated_at' => now('UTC')]);
    }
}
