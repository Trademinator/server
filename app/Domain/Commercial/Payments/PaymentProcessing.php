<?php

namespace App\Domain\Commercial\Payments;

use App\Domain\Commercial\Billing\Reconciliation;
use App\Domain\Commercial\Billing\Taxes;
use App\Domain\Commercial\BillingCurrencies;
use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\CreditPackages;
use App\Domain\Commercial\Emergency;
use App\Domain\Commercial\RecurringSubscriptions;
use App\Jobs\ProcessCommercialPayment;
use App\Jobs\ReconcileCommercialFinance;
use App\Models\User;
use App\Notifications\CommercialNotice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final class PaymentProcessing
{
    public function __construct(
        private readonly CommercialAccounts $accounts,
        private readonly RecurringSubscriptions $subscriptions,
        private readonly ProviderSettings $settings,
        private readonly CreditPackages $packages,
        private readonly BillingCurrencies $currencies,
        private readonly StripeProvider $stripe,
        private readonly PayPalProvider $paypal,
        private readonly Taxes $taxes,
        private readonly Reconciliation $finance,
    ) {}

    public function adapter(string $provider): PaymentProvider
    {
        return match ($provider) {
            'stripe' => $this->stripe, 'paypal' => $this->paypal,
            default => throw new InvalidArgumentException('Unknown payment provider.'),
        };
    }

    /** The displayed price, environment and recurring consent must be confirmed explicitly. */
    public function prepare(User $user, array $input, array $evidence): object
    {
        return $this->accounts->locked($user, function () use ($user, $input, $evidence): object {
            if (Emergency::frozen($user->getKey()) || $user->fresh()->suspended_at || ! $user->hasVerifiedEmail()) {
                throw new InvalidArgumentException('An active verified account is required.');
            }
            $kind = $input['kind'];
            if (! in_array($kind, ['one_time', 'initial', 'resume', 'switch'], true)) {
                throw new InvalidArgumentException('Unknown purchase type.');
            }
            $configuration = $this->settings->selected($input['provider'], $input['currency'], $kind !== 'one_time');
            if ($configuration->environment !== $input['environment']) {
                throw new InvalidArgumentException('The payment environment changed. Review the purchase again.');
            }
            $this->currencies->requireEligible($user, $input['currency']);
            $existing = DB::table('commercial_payment_checkouts')->where('id', $input['request_id'])->first();
            if ($existing) {
                if ($existing->user_id !== $user->getKey() || $existing->provider !== $input['provider'] || $existing->environment !== $input['environment']
                    || $existing->kind !== $kind || $existing->currency !== $input['currency'] || (int) json_decode($existing->consent, true)['amount_minor'] !== $input['amount_minor']
                    || json_decode($existing->consent, true)['price_id'] !== $input['price_id']) {
                    throw new InvalidArgumentException('This checkout request was already used.');
                }

                return $existing;
            }
            if ($kind !== 'one_time' && DB::table('commercial_payment_checkouts')->where('user_id', $user->getKey())
                ->where('kind', '!=', 'one_time')->whereIn('status', ['prepared', 'pending'])->where('expires_at', '>', now('UTC'))->exists()) {
                throw new InvalidArgumentException('Complete or cancel your existing payment authorization first.');
            }
            $current = $this->subscriptions->current($user);
            $purchase = match ($kind) {
                'initial' => $current?->status === 'pending'
                    ? (DB::table('commercial_credit_purchases')->where('subscription_id', $current->id)->where('kind', 'initial')->where('status', 'pending')->first()
                        ?? throw new InvalidArgumentException('Cancel the expired subscription request before starting again.'))
                    : $this->subscriptions->start($user, $input['package'], $input['currency']),
                'resume' => $this->subscriptions->resume($user),
                'one_time' => $this->subscriptions->oneTime($user, $input['package'], $input['currency']),
                'switch' => null,
            };
            if ($kind === 'switch' && ($current?->status !== 'active' || $current->scheduled_change
                || DB::table('commercial_credit_purchases')->where('subscription_id', $current->id)->where('status', 'pending')->exists())) {
                throw new InvalidArgumentException('Resolve pending subscription changes or payments before changing provider.');
            }
            $priceId = $purchase?->price_id ?? $current->price_id;
            $amount = (int) ($purchase?->amount_minor ?? $current->amount_minor);
            $currency = $purchase?->currency ?? $current->currency;
            if ($priceId !== $input['price_id'] || $amount !== $input['amount_minor'] || $currency !== $input['currency']) {
                throw new InvalidArgumentException('The purchase price changed. Review and confirm the current price.');
            }
            $this->taxes->requireReady($user, $configuration->environment);
            $tax = $purchase?->tax_snapshot ? json_decode($purchase->tax_snapshot, true, flags: JSON_THROW_ON_ERROR) : $this->taxes->quote($user, $amount, $currency);
            if (($this->taxes->profile($user) || $configuration->environment === 'live')
                && ! hash_equals($tax['hash'], (string) ($input['tax_quote_hash'] ?? ''))) {
                throw new InvalidArgumentException('Billing address or tax changed. Review the total before paying.');
            }
            $expires = CarbonImmutable::now('UTC')->startOfSecond()->addHour();
            if ($purchase) {
                DB::table('commercial_credit_purchases')->where('id', $purchase->id)->update(['expires_at' => $expires]);
            }
            $subscription = $purchase?->subscription_id ? $this->subscriptions->current($user) : $current;
            $agreement = DB::table('commercial_payment_agreements')->where('user_id', $user->getKey())->first();
            DB::table('commercial_payment_checkouts')->insert([
                'id' => $input['request_id'], 'user_id' => $user->getKey(), 'purchase_id' => $purchase?->id,
                'subscription_id' => $kind === 'one_time' ? null : $subscription?->id,
                'subscription_revision' => $kind === 'one_time' ? null : $subscription?->revision,
                'previous_agreement_id' => $agreement?->id, 'provider' => $configuration->provider, 'environment' => $configuration->environment,
                'kind' => $kind, 'status' => 'prepared', 'currency' => $currency, 'amount_minor' => $tax['total_minor'],
                'credits' => $purchase?->credits ?? $this->packages->version($priceId)->credits, 'expires_at' => $expires,
                'consent' => json_encode(['version' => 'COM6-1', 'tax' => $tax, 'recurring' => $kind !== 'one_time',
                    'price_id' => $priceId, 'amount_minor' => $amount, 'currency' => $currency,
                    'environment' => $configuration->environment, 'authorized_at' => now('UTC')->toIso8601String(), ...$evidence], JSON_THROW_ON_ERROR),
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);

            return $this->checkout($input['request_id']);
        });
    }

    public function checkout(string $id): object
    {
        return DB::table('commercial_payment_checkouts')->where('id', $id)->first()
            ?? throw new InvalidArgumentException('Unknown payment checkout.');
    }

    public function processCheckout(string $id): void
    {
        $checkout = $this->checkout($id);
        if (! in_array($checkout->status, ['prepared', 'pending'], true)) {
            return;
        }
        $user = User::find($checkout->user_id);
        if (! $user) {
            return;
        }
        DB::table('commercial_payment_checkouts')->where('id', $id)->whereNull('started_at')->update(['started_at' => now('UTC')]);
        try {
            $this->accounts->locked($user, function () use ($user, $id): void {
                $checkout = $this->checkout($id);
                if (! in_array($checkout->status, ['prepared', 'pending'], true)) {
                    return;
                }
                $valid = $this->checkoutCurrent($user, $checkout);
                $adapter = $this->adapter($checkout->provider);
                if (! $checkout->remote_id) {
                    if (! $valid) {
                        $this->updateCheckout($id, ['status' => 'expired']);

                        return;
                    }
                    if (CarbonImmutable::parse($checkout->started_at, 'UTC')->addMinutes(10)->isPast()) {
                        $this->updateCheckout($id, ['status' => 'review', 'review_reason' => 'creation_outcome_unknown']);

                        return;
                    }
                    $remote = $adapter->checkout($checkout);
                    if ($remote['url'] !== null && ! $this->approvalUrl($checkout->provider, $checkout->environment, $remote['url'])) {
                        throw new InvalidArgumentException('Unexpected payment approval URL.');
                    }
                    $this->updateCheckout($id, ['remote_id' => $remote['id'], 'approval_url' => $remote['url'], 'status' => 'pending']);

                    return;
                }
                $result = $adapter->inspectCheckout($checkout, $valid);
                if ($result['status'] === 'paid') {
                    $this->confirm($user, $checkout->purchase_id, $result);
                    $this->updateCheckout($id, ['status' => 'completed']);
                } elseif ($result['status'] === 'authorized') {
                    if (! $valid) {
                        $this->updateCheckout($id, ['status' => 'expired']);

                        return;
                    }
                    $taxSnapshot = json_decode($checkout->consent, true)['tax'] ?? null;
                    $this->taxes->verifyCountry((object) ['tax_snapshot' => $taxSnapshot ? json_encode($taxSnapshot, JSON_THROW_ON_ERROR) : null],
                        $result['country'] ?? '', $checkout->environment);
                    $agreementId = (string) Str::uuid7();
                    DB::table('commercial_payment_agreements')->updateOrInsert(['user_id' => $user->getKey()], [
                        'id' => $agreementId, 'subscription_id' => $checkout->subscription_id, 'provider' => $checkout->provider,
                        'environment' => $checkout->environment, 'status' => 'active',
                        'payment_method' => Crypt::encryptString(json_encode($result['method'], JSON_THROW_ON_ERROR)),
                        'authorized_at' => now('UTC'), 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                    ]);
                    $this->country($user, $checkout->provider, $checkout->remote_id, $result);
                    $this->accounts->event($user, 'payment_agreement.authorized', ['agreement_id' => $agreementId,
                        'provider' => $checkout->provider, 'environment' => $checkout->environment, 'checkout_id' => $id], $user->getKey());
                    $this->updateCheckout($id, ['status' => 'completed']);
                    if ($checkout->purchase_id) {
                        DB::table('commercial_credit_purchases')->where('id', $checkout->purchase_id)->update(['expires_at' => now('UTC')->addDays(8)]);
                        $this->attempt($user, $this->purchase($checkout->purchase_id), 0);
                    }
                } elseif (in_array($result['status'], ['expired', 'failed'], true) || ! $valid) {
                    $this->updateCheckout($id, ['status' => $result['status'] === 'failed' ? 'failed' : 'expired']);
                } else {
                    $this->updateCheckout($id, []);
                }
            });
        } catch (InvalidArgumentException $exception) {
            $this->updateCheckout($id, ['status' => 'review', 'review_reason' => 'provider_evidence_mismatch']);
            $this->accounts->event($user, 'payment.review_required', ['checkout_id' => $id, 'reason' => 'provider_evidence_mismatch']);
        }
    }

    public function processAttempt(string $id): void
    {
        $attempt = DB::table('commercial_payment_attempts')->where('id', $id)->first();
        if (! $attempt || ! in_array($attempt->status, ['prepared', 'pending', 'failed'], true) || ($attempt->status === 'failed' && ! $attempt->remote_id)) {
            return;
        }
        $user = User::find($attempt->user_id);
        if (! $user) {
            return;
        }
        DB::table('commercial_payment_attempts')->where('id', $id)->whereNull('started_at')->update(['started_at' => now('UTC')]);
        try {
            $this->accounts->locked($user, function () use ($user, $id): void {
                $attempt = DB::table('commercial_payment_attempts')->where('id', $id)->first();
                if (! in_array($attempt->status, ['prepared', 'pending', 'failed'], true)) {
                    return;
                }
                $purchase = $this->purchase($attempt->purchase_id);
                if ($purchase->status === 'confirmed') {
                    $this->updateAttempt($id, ['status' => 'completed']);

                    return;
                }
                $agreement = DB::table('commercial_payment_agreements')->where('user_id', $user->getKey())->first();
                $adapter = $this->adapter($attempt->provider);
                if ($attempt->remote_id) {
                    $result = $adapter->inspectCharge($attempt, $purchase);
                } else {
                    if (! $this->canCharge($user, $purchase, $agreement) || $agreement->id !== $attempt->agreement_id) {
                        $this->updateAttempt($id, ['status' => 'cancelled']);

                        return;
                    }
                    if (CarbonImmutable::parse($attempt->started_at, 'UTC')->addMinutes(10)->isPast()) {
                        $this->updateAttempt($id, ['status' => 'review', 'review_reason' => 'charge_outcome_unknown']);

                        return;
                    }
                    $result = $adapter->charge($attempt, $purchase, json_decode(Crypt::decryptString($agreement->payment_method), true, flags: JSON_THROW_ON_ERROR));
                    $this->updateAttempt($id, ['remote_id' => $result['id'] ?: null, 'status' => 'pending']);
                }
                if ($result['status'] === 'paid') {
                    try {
                        $this->confirm($user, $purchase->id, $result);
                    } catch (InvalidArgumentException) {
                        $this->updateAttempt($id, ['status' => 'review', 'review_reason' => 'provider_evidence_mismatch']);

                        return;
                    }
                    $this->updateAttempt($id, ['status' => 'completed', 'next_attempt_at' => null]);
                } elseif ($result['status'] === 'failed') {
                    if ($attempt->status === 'failed') {
                        return;
                    }
                    $first = $attempt->first_failed_at ? CarbonImmutable::parse($attempt->first_failed_at, 'UTC') : CarbonImmutable::now('UTC');
                    $final = (int) $attempt->number >= 3;
                    $next = $final ? null : $first->addDays([1, 3, 7][(int) $attempt->number]);
                    $this->updateAttempt($id, ['status' => 'failed', 'first_failed_at' => $first, 'next_attempt_at' => $next]);
                    $this->subscriptions->fail($user, $purchase->id, $final);
                    $this->notice($user, $final ? 'Recurring billing suspended' : 'Recurring payment failed', $final
                        ? 'No credits were issued. Your existing credits remain available. Review your payment method to resume purchases.'
                        : 'No credits were issued. Your existing credits remain available. The next payment attempt is '.$next->toIso8601ZuluString().'.');
                } else {
                    $this->updateAttempt($id, ['status' => 'pending']);
                }
            });
        } catch (InvalidArgumentException $exception) {
            $this->updateAttempt($id, ['status' => 'review', 'review_reason' => 'provider_evidence_mismatch']);
            $this->accounts->event($user, 'payment.review_required', ['attempt_id' => $id, 'reason' => 'provider_evidence_mismatch']);
        }
    }

    /** Called by the dedicated commercial queue dispatcher; each attempt has a durable unique key. */
    public function dispatchDue(): int
    {
        $count = 0;
        DB::table('commercial_payment_checkouts')->whereIn('status', ['prepared', 'pending'])->orderBy('id')->chunkById(100, function ($rows) use (&$count): void {
            foreach ($rows as $row) {
                ProcessCommercialPayment::dispatch('checkout', $row->id);
                $count++;
            }
        });
        DB::table('commercial_recurring_subscriptions')->where('status', 'active')->where('next_renewal_at', '<=', now('UTC'))
            ->orderBy('user_id')->chunkById(100, function ($rows): void {
                foreach ($rows as $row) {
                    $user = User::find($row->user_id);
                    if (! $user) {
                        continue;
                    }
                    $this->accounts->locked($user, function () use ($user): void {
                        $agreement = DB::table('commercial_payment_agreements')->where('user_id', $user->getKey())->first();
                        if (! $agreement || $agreement->status !== 'active' || $user->fresh()->suspended_at || Emergency::frozen($user->getKey())) {
                            return;
                        }
                        $subscription = $this->subscriptions->current($user);
                        if ($agreement->subscription_id !== $subscription->id || ! $this->settings->mayCharge($agreement->provider, $agreement->environment, $subscription->currency)) {
                            return;
                        }
                        try {
                            $purchase = $this->subscriptions->renewal($user);
                            if (! DB::table('commercial_payment_attempts')->where('purchase_id', $purchase->id)->exists()) {
                                $this->attempt($user, $purchase, 0);
                            }
                        } catch (InvalidArgumentException) {
                            $this->accounts->event($user, 'payment.renewal_review_required', ['subscription_id' => $subscription->id]);
                        }
                    });
                }
            }, 'user_id');
        DB::table('commercial_payment_attempts')->where('status', 'failed')->where('next_attempt_at', '<=', now('UTC'))
            ->orderBy('id')->chunkById(100, function ($rows) use (&$count): void {
                foreach ($rows as $row) {
                    ProcessCommercialPayment::dispatch('retry', $row->id);
                    $count++;
                }
            });
        DB::table('commercial_payment_attempts')->whereIn('status', ['prepared', 'pending'])->orderBy('id')->chunkById(100, function ($rows) use (&$count): void {
            foreach ($rows as $row) {
                ProcessCommercialPayment::dispatch('attempt', $row->id);
                $count++;
            }
        });

        return $count;
    }

    public function processRetry(string $id): void
    {
        $row = DB::table('commercial_payment_attempts')->where('id', $id)->first();
        $user = $row ? User::find($row->user_id) : null;
        if (! $user) {
            return;
        }
        $this->accounts->locked($user, function () use ($user, $id): void {
            $row = DB::table('commercial_payment_attempts')->where('id', $id)->first();
            if ($row->status !== 'failed' || ! $row->next_attempt_at || CarbonImmutable::parse($row->next_attempt_at, 'UTC')->isFuture()) {
                return;
            }
            $purchase = $this->purchase($row->purchase_id);
            $agreement = DB::table('commercial_payment_agreements')->where('user_id', $user->getKey())->first();
            if ($agreement?->id === $row->agreement_id && $this->canCharge($user, $purchase, $agreement)) {
                $result = $this->adapter($row->provider)->prepareRetry($row, $purchase);
                if ($result['status'] === 'paid') {
                    try {
                        $this->confirm($user, $purchase->id, $result);
                        $this->updateAttempt($row->id, ['status' => 'completed', 'next_attempt_at' => null]);
                    } catch (InvalidArgumentException) {
                        $this->updateAttempt($row->id, ['status' => 'review', 'review_reason' => 'provider_evidence_mismatch', 'next_attempt_at' => null]);
                    }

                    return;
                }
                if ($result['status'] !== 'failed') {
                    $this->updateAttempt($row->id, ['status' => 'pending', 'next_attempt_at' => null]);

                    return;
                }
                $this->attempt($user, $purchase, (int) $row->number + 1, $row->first_failed_at);
            }
            DB::table('commercial_payment_attempts')->where('id', $id)->update(['next_attempt_at' => null]);
        });
    }

    /** Webhooks are wakeups; fresh provider reads decide money status, irrespective of event order. */
    public function webhook(string $provider, string $environment, string $body, array $headers): void
    {
        $event = $this->adapter($provider)->verifyWebhook($environment, $body, $headers);
        if (! is_string($event['id'] ?? null) || ! preg_match('/^[A-Za-z0-9_.:-]{1,180}$/D', $event['id'])) {
            throw new InvalidArgumentException('Invalid webhook event identifier.');
        }
        $id = hash('sha256', $provider.':'.$environment.':'.$event['id']);
        DB::table('commercial_payment_webhooks')->insertOrIgnore(['id' => $id, 'provider' => $provider,
            'environment' => $environment, 'event_id' => $event['id'], 'payload_hash' => hash('sha256', $body), 'received_at' => now('UTC')]);
        $resource = $provider === 'stripe' ? ($event['data']['object'] ?? []) : ($event['resource'] ?? []);
        $remoteId = $resource['supplementary_data']['related_ids']['order_id'] ?? $resource['id'] ?? '';
        $checkoutId = $resource['metadata']['checkout_id'] ?? null;
        $query = DB::table('commercial_payment_checkouts')->where('provider', $provider)->where('environment', $environment);
        $query->where(function ($query) use ($remoteId, $checkoutId): void {
            $query->where('remote_id', $remoteId);
            if (is_string($checkoutId)) {
                $query->orWhere('id', $checkoutId);
            }
        })->pluck('id')->each(fn (string $id) => ProcessCommercialPayment::dispatch('checkout', $id));
        DB::table('commercial_payment_attempts')->where('provider', $provider)->where('environment', $environment)
            ->where('remote_id', $remoteId)->pluck('id')->each(fn (string $id) => ProcessCommercialPayment::dispatch('attempt', $id));
        $this->finance->wake($provider, $environment, $event);
    }

    private function checkoutCurrent(User $user, object $checkout): bool
    {
        if (Emergency::frozen($user->getKey()) || $user->fresh()->suspended_at || CarbonImmutable::parse($checkout->expires_at, 'UTC')->isPast()) {
            return false;
        }
        if ($checkout->kind !== 'one_time') {
            $subscription = $this->subscriptions->current($user);
            $agreementId = DB::table('commercial_payment_agreements')->where('user_id', $user->getKey())->value('id');
            if ($subscription?->id !== $checkout->subscription_id || (int) $subscription->revision !== (int) $checkout->subscription_revision
                || $agreementId !== $checkout->previous_agreement_id) {
                return false;
            }
        }
        try {
            return $this->settings->selected($checkout->provider, $checkout->currency, $checkout->kind !== 'one_time')->environment === $checkout->environment;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    private function canCharge(User $user, object $purchase, ?object $agreement): bool
    {
        $subscription = $this->subscriptions->current($user);
        try {
            $this->taxes->requireReady($user, $agreement?->environment ?? 'live');
            $country = DB::table('commercial_billing_profiles')->where('user_id', $user->getKey())->value('country') ?? '';
            $this->taxes->verifyCountry($purchase, $country, $agreement?->environment ?? 'live');
        } catch (InvalidArgumentException) {
            return false;
        }

        return ! Emergency::frozen($user->getKey()) && ! $user->fresh()->suspended_at && $user->hasVerifiedEmail() && $purchase->status === 'pending'
            && in_array($purchase->currency, $this->currencies->eligible($user), true)
            && CarbonImmutable::parse($purchase->expires_at, 'UTC')->isFuture()
            && $agreement?->status === 'active' && $agreement->subscription_id === $purchase->subscription_id
            && $subscription?->id === $purchase->subscription_id && (int) $subscription->revision === (int) $purchase->subscription_revision
            && $subscription->status === match ($purchase->kind) {
                'initial' => 'pending', 'resume' => 'paused', default => 'active'
            }
        && $this->settings->mayCharge($agreement->provider, $agreement->environment, $purchase->currency);
    }

    private function attempt(User $user, object $purchase, int $number, ?string $firstFailure = null): void
    {
        $agreement = DB::table('commercial_payment_agreements')->where('user_id', $user->getKey())->first();
        if (! $this->canCharge($user, $purchase, $agreement)) {
            return;
        }
        DB::table('commercial_payment_attempts')->insertOrIgnore(['id' => (string) Str::uuid7(), 'purchase_id' => $purchase->id,
            'user_id' => $user->getKey(), 'agreement_id' => $agreement->id, 'provider' => $agreement->provider, 'environment' => $agreement->environment,
            'number' => $number, 'status' => 'prepared', 'first_failed_at' => $firstFailure, 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
    }

    private function confirm(User $user, string $purchaseId, array $result): void
    {
        DB::transaction(function () use ($user, $purchaseId, $result): void {
            $this->taxes->verifyCountry($this->purchase($purchaseId), $result['country'] ?? '', $result['receipt']['environment']);
            $this->country($user, $result['receipt']['provider'], $result['receipt']['reference'], $result);
            $this->currencies->requireEligible($user, $result['receipt']['currency']);
            $this->subscriptions->confirmPayment($user, $purchaseId, $result['receipt']);
        });
        ReconcileCommercialFinance::dispatch('purchase', $purchaseId);
        $this->notice($user, 'Credit purchase confirmed', 'Your payment was confirmed and the purchased credits are available in your wallet.');
    }

    private function country(User $user, string $provider, string $reference, array $result): void
    {
        if (is_string($result['country'] ?? null) && preg_match('/^[A-Z]{2}$/D', $result['country'])) {
            $this->currencies->recordVerifiedCountry($user, $result['country'], $provider, $reference);
        }
    }

    private function purchase(string $id): object
    {
        return DB::table('commercial_credit_purchases')->where('id', $id)->first()
            ?? throw new InvalidArgumentException('Unknown purchase.');
    }

    private function updateCheckout(string $id, array $values): void
    {
        DB::table('commercial_payment_checkouts')->where('id', $id)->update([...$values, 'checked_at' => now('UTC'), 'updated_at' => now('UTC')]);
    }

    private function updateAttempt(string $id, array $values): void
    {
        DB::table('commercial_payment_attempts')->where('id', $id)->update([...$values, 'checked_at' => now('UTC'), 'updated_at' => now('UTC')]);
    }

    private function approvalUrl(string $provider, string $environment, string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        $allowed = $provider === 'stripe' ? ['checkout.stripe.com'] : ($environment === 'sandbox' ? ['www.sandbox.paypal.com', 'sandbox.paypal.com'] : ['www.paypal.com', 'paypal.com']);

        return parse_url($url, PHP_URL_SCHEME) === 'https' && in_array($host, $allowed, true) && ! parse_url($url, PHP_URL_USER);
    }

    private function notice(User $user, string $title, string $message): void
    {
        DB::afterCommit(function () use ($user, $title, $message): void {
            try {
                $user->notify((new CommercialNotice($title, $message))->onQueue('commercial'));
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }
}
