<?php

namespace App\Domain\Commercial\Payments;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

final class StripeProvider implements PaymentProvider
{
    public function __construct(private readonly ProviderSettings $settings) {}

    public function checkout(object $checkout): array
    {
        $metadata = ['checkout_id' => $checkout->id, 'user_id' => $checkout->user_id, 'purchase_id' => $checkout->purchase_id ?? ''];
        $data = ['client_reference_id' => $checkout->id, 'metadata' => $metadata, 'payment_method_types' => ['card'],
            'success_url' => route('payments.show', $checkout->id), 'cancel_url' => route('payments.show', $checkout->id),
            'expires_at' => CarbonImmutable::parse($checkout->expires_at, 'UTC')->timestamp];
        if ($checkout->kind !== 'one_time') {
            $customer = $this->request($checkout->environment, 'POST', 'customers', ['metadata' => ['user_id' => $checkout->user_id]], 'customer:'.$checkout->id);
            $data += ['mode' => 'setup', 'currency' => strtolower($checkout->currency), 'customer' => $customer['id'],
                'setup_intent_data' => ['metadata' => $metadata], 'billing_address_collection' => 'required'];
        } else {
            $data += ['mode' => 'payment', 'billing_address_collection' => 'required', 'payment_intent_data' => ['metadata' => $metadata],
                'line_items' => [['quantity' => 1, 'price_data' => ['currency' => strtolower($checkout->currency),
                    'unit_amount' => $checkout->amount_minor, 'product_data' => ['name' => 'Trademinator '.$checkout->credits.' credits']]]]];
        }
        $session = $this->request($checkout->environment, 'POST', 'checkout/sessions', $data, 'checkout:'.$checkout->id);
        $this->mode($session, $checkout->environment);

        return ['id' => $session['id'], 'url' => $session['url'] ?? null];
    }

    public function inspectCheckout(object $checkout, bool $mayCapture): array
    {
        $session = $this->request($checkout->environment, 'GET', 'checkout/sessions/'.$this->id($checkout->remote_id));
        $this->mode($session, $checkout->environment);
        if (($session['client_reference_id'] ?? null) !== $checkout->id || ($session['metadata']['user_id'] ?? null) !== $checkout->user_id) {
            throw new InvalidArgumentException('Provider checkout identity mismatch.');
        }
        if (($session['status'] ?? null) === 'expired') {
            return ['status' => 'expired'];
        }
        if (($session['status'] ?? null) !== 'complete') {
            return ['status' => 'pending'];
        }
        if ($checkout->kind === 'one_time') {
            if (($session['mode'] ?? null) !== 'payment' || ($session['payment_status'] ?? null) !== 'paid') {
                return ['status' => 'pending'];
            }
            $intent = $this->request($checkout->environment, 'GET', 'payment_intents/'.$this->id($session['payment_intent']), ['expand' => ['latest_charge']]);

            return $this->payment($intent, $checkout->environment, $checkout->purchase_id, $checkout->user_id);
        }
        if (($session['mode'] ?? null) !== 'setup') {
            throw new InvalidArgumentException('Expected recurring payment authorization.');
        }
        $intent = $this->request($checkout->environment, 'GET', 'setup_intents/'.$this->id($session['setup_intent']));
        $this->mode($intent, $checkout->environment);
        if (($intent['status'] ?? null) !== 'succeeded' || ($intent['usage'] ?? null) !== 'off_session') {
            return ['status' => 'pending'];
        }
        if (($intent['customer'] ?? null) !== ($session['customer'] ?? null) || ($intent['metadata']['checkout_id'] ?? null) !== $checkout->id) {
            throw new InvalidArgumentException('Payment authorization identity mismatch.');
        }
        $method = $this->request($checkout->environment, 'GET', 'payment_methods/'.$this->id($intent['payment_method']));
        if (($method['customer'] ?? null) !== $session['customer']) {
            throw new InvalidArgumentException('Payment method owner mismatch.');
        }

        return ['status' => 'authorized', 'method' => ['customer' => $session['customer'], 'payment_method' => $method['id']],
            'country' => $method['billing_details']['address']['country'] ?? ''];
    }

    public function charge(object $attempt, object $purchase, array $method): array
    {
        $intent = $this->request($attempt->environment, 'POST', 'payment_intents', [
            'amount' => $purchase->amount_minor, 'currency' => strtolower($purchase->currency),
            'customer' => $method['customer'], 'payment_method' => $method['payment_method'],
            'payment_method_types' => ['card'], 'off_session' => 'true', 'confirm' => 'true',
            'metadata' => ['purchase_id' => $purchase->id, 'user_id' => $purchase->user_id, 'attempt_id' => $attempt->id],
            'expand' => ['latest_charge'],
        ], 'charge:'.$attempt->id);

        return ['id' => $this->id($intent['id']), 'status' => 'pending'];
    }

    public function inspectCharge(object $attempt, object $purchase): array
    {
        $intent = $this->request($attempt->environment, 'GET', 'payment_intents/'.$this->id($attempt->remote_id), ['expand' => ['latest_charge']]);

        return $this->payment($intent, $attempt->environment, $purchase->id, $purchase->user_id);
    }

    public function prepareRetry(object $attempt, object $purchase): array
    {
        $intent = $this->request($attempt->environment, 'GET', 'payment_intents/'.$this->id($attempt->remote_id), ['expand' => ['latest_charge']]);
        $result = $this->payment($intent, $attempt->environment, $purchase->id, $purchase->user_id);
        if ($result['status'] !== 'failed' || $intent['status'] === 'canceled') {
            return $result;
        }
        $intent = $this->request($attempt->environment, 'POST', 'payment_intents/'.$this->id($attempt->remote_id).'/cancel', [], 'cancel:'.$attempt->id);
        if (($intent['status'] ?? null) !== 'canceled') {
            throw new RuntimeException('Previous Stripe attempt has not been cancelled.');
        }

        return ['status' => 'failed'];
    }

    private function payment(array $intent, string $environment, string $purchaseId, string $userId): array
    {
        $this->mode($intent, $environment);
        if (($intent['metadata']['purchase_id'] ?? null) !== $purchaseId || ($intent['metadata']['user_id'] ?? null) !== $userId) {
            throw new InvalidArgumentException('Provider payment identity mismatch.');
        }
        if (in_array($intent['status'] ?? null, ['requires_payment_method', 'requires_action', 'canceled'], true)) {
            return ['status' => 'failed'];
        }
        if (($intent['status'] ?? null) !== 'succeeded') {
            return ['status' => 'pending'];
        }
        $charge = $intent['latest_charge'] ?? null;
        if (! is_array($charge) || ($charge['paid'] ?? false) !== true || ($charge['captured'] ?? false) !== true
            || ($charge['refunded'] ?? false) || ($charge['amount_refunded'] ?? 0) !== 0
            || ($intent['amount_received'] ?? null) !== ($charge['amount_captured'] ?? null)) {
            throw new InvalidArgumentException('Payment is not a complete, unreversed capture.');
        }

        return ['status' => 'paid', 'receipt' => ['provider' => 'stripe', 'environment' => $environment,
            'reference' => $intent['id'], 'amount_minor' => (int) $intent['amount_received'],
            'currency' => strtoupper($intent['currency']), 'occurred_at' => CarbonImmutable::createFromTimestampUTC($charge['created'])->toIso8601ZuluString()],
            'country' => $charge['billing_details']['address']['country'] ?? ''];
    }

    public function verifyWebhook(string $environment, string $body, array $headers): array
    {
        $secret = $this->settings->credentials('stripe', $environment)['webhook_secret'];
        $parts = explode(',', $headers['stripe-signature'] ?? '');
        $timestamp = null;
        $signatures = [];
        foreach ($parts as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }
        if (! $timestamp || abs(now('UTC')->timestamp - $timestamp) > 300) {
            throw new InvalidArgumentException('Invalid webhook signature.');
        }
        $expected = hash_hmac('sha256', $timestamp.'.'.$body, $secret);
        if (! array_filter($signatures, fn (string $signature): bool => hash_equals($expected, $signature))) {
            throw new InvalidArgumentException('Invalid webhook signature.');
        }
        $event = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $this->mode($event, $environment);

        return $event;
    }

    private function request(string $environment, string $method, string $path, array $data = [], ?string $key = null): array
    {
        $http = Http::withBasicAuth($this->settings->credentials('stripe', $environment)['secret_key'], '')
            ->acceptJson()->asForm()->connectTimeout(5)->timeout(20)
            ->withHeaders(['Stripe-Version' => '2026-11-18.endive', ...($key ? ['Idempotency-Key' => $key] : [])]);
        $response = $method === 'GET' ? $http->get('https://api.stripe.com/v1/'.$path, $data) : $http->post('https://api.stripe.com/v1/'.$path, $data);
        if ($response->status() === 402 && is_array($response->json('error.payment_intent'))) {
            return $response->json('error.payment_intent');
        }
        if (! $response->successful() || ! is_array($response->json())) {
            throw new RuntimeException('Stripe request did not complete. HTTP '.$response->status());
        }

        return $response->json();
    }

    private function mode(array $object, string $environment): void
    {
        if (($object['livemode'] ?? null) !== ($environment === 'live')) {
            throw new InvalidArgumentException('Stripe environment mismatch.');
        }
    }

    private function id(string $id): string
    {
        if (! preg_match('/^[A-Za-z0-9_]+$/D', $id)) {
            throw new InvalidArgumentException('Invalid provider object identifier.');
        }

        return $id;
    }
}
