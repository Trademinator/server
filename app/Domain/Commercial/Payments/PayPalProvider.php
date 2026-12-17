<?php

namespace App\Domain\Commercial\Payments;

use App\Domain\Commercial\CreditPackages;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

final class PayPalProvider implements PaymentProvider
{
    public function __construct(private readonly ProviderSettings $settings) {}

    public function checkout(object $checkout): array
    {
        $context = ['return_url' => route('payments.show', $checkout->id), 'cancel_url' => route('payments.show', $checkout->id),
            'brand_name' => 'Trademinator', 'shipping_preference' => 'NO_SHIPPING'];
        if ($checkout->kind !== 'one_time') {
            $result = $this->request($checkout->environment, 'POST', 'v3/vault/setup-tokens', [
                'customer' => ['merchant_customer_id' => $checkout->user_id],
                'payment_source' => ['paypal' => ['description' => 'Trademinator '.$checkout->credits.' credits, '.$checkout->currency.' '.CreditPackages::money($checkout->amount_minor).' monthly. Cancel or pause in Trademinator.',
                    'usage_type' => 'MERCHANT', 'usage_pattern' => 'SUBSCRIPTION_PREPAID', 'customer_type' => 'CONSUMER',
                    'permit_multiple_payment_tokens' => true, 'experience_context' => $context]],
            ], 'setup:'.$checkout->id);
        } else {
            $result = $this->request($checkout->environment, 'POST', 'v2/checkout/orders', [
                'intent' => 'CAPTURE', 'purchase_units' => [$this->unit($checkout->environment, $checkout->purchase_id, $checkout->id, $checkout->amount_minor, $checkout->currency)],
                'payment_source' => ['paypal' => ['experience_context' => [...$context, 'user_action' => 'PAY_NOW']]],
            ], 'order:'.$checkout->id);
        }

        return ['id' => $result['id'], 'url' => collect($result['links'] ?? [])->first(fn (array $link): bool => in_array($link['rel'], ['approve', 'payer-action'], true))['href'] ?? null];
    }

    public function inspectCheckout(object $checkout, bool $mayCapture): array
    {
        if ($checkout->kind === 'one_time') {
            return $this->inspectOrder($checkout->environment, $checkout->remote_id, $checkout->purchase_id, $mayCapture, $checkout->id);
        }
        $setup = $this->request($checkout->environment, 'GET', 'v3/vault/setup-tokens/'.$this->id($checkout->remote_id));
        if (($setup['status'] ?? null) !== 'APPROVED') {
            return ['status' => 'pending'];
        }
        if (! $mayCapture) {
            return ['status' => 'expired'];
        }
        $token = $this->request($checkout->environment, 'POST', 'v3/vault/payment-tokens', [
            'payment_source' => ['token' => ['id' => $checkout->remote_id, 'type' => 'SETUP_TOKEN']],
        ], 'token:'.$checkout->id);
        if (empty($token['id']) || empty($token['customer']['id']) || ($token['customer']['id'] ?? null) !== ($setup['customer']['id'] ?? null)) {
            throw new InvalidArgumentException('PayPal authorization identity mismatch.');
        }

        return ['status' => 'authorized', 'method' => ['vault_id' => $token['id'], 'customer' => $token['customer']['id']],
            'country' => $token['payment_source']['paypal']['address']['country_code'] ?? ''];
    }

    public function charge(object $attempt, object $purchase, array $method): array
    {
        $result = $this->request($attempt->environment, 'POST', 'v2/checkout/orders', [
            'intent' => 'CAPTURE', 'purchase_units' => [$this->unit($attempt->environment, $purchase->id, $attempt->id, $purchase->total_minor ?? $purchase->amount_minor, $purchase->currency)],
            'payment_source' => ['paypal' => ['vault_id' => $method['vault_id'],
                'stored_credential' => ['payment_initiator' => 'MERCHANT', 'usage' => 'SUBSEQUENT', 'usage_pattern' => 'SUBSCRIPTION_PREPAID']]],
        ], 'charge:'.$attempt->id, true);
        if (isset($result['_declined'])) {
            return ['id' => '', 'status' => 'failed'];
        }

        return ['id' => $this->id($result['id']), 'status' => 'pending'];
    }

    public function inspectCharge(object $attempt, object $purchase): array
    {
        return $this->inspectOrder($attempt->environment, $attempt->remote_id, $purchase->id, false, $attempt->id);
    }

    public function prepareRetry(object $attempt, object $purchase): array
    {
        return $attempt->remote_id ? $this->inspectCharge($attempt, $purchase) : ['status' => 'failed'];
    }

    private function inspectOrder(string $environment, string $id, string $purchaseId, bool $mayCapture, string $key): array
    {
        $order = $this->request($environment, 'GET', 'v2/checkout/orders/'.$this->id($id));
        $this->identity($order, $environment, $purchaseId);
        if (($order['status'] ?? null) === 'APPROVED' && $mayCapture) {
            $this->request($environment, 'POST', 'v2/checkout/orders/'.$this->id($id).'/capture', [], 'capture:'.$key);
            $order = $this->request($environment, 'GET', 'v2/checkout/orders/'.$this->id($id));
        }

        return $this->orderPayment($order, $environment, $purchaseId);
    }

    private function orderPayment(array $order, string $environment, string $purchaseId): array
    {
        $this->identity($order, $environment, $purchaseId);
        $capture = $order['purchase_units'][0]['payments']['captures'][0] ?? null;
        if (($order['status'] ?? null) === 'VOIDED' || in_array($capture['status'] ?? null, ['DECLINED', 'FAILED'], true)) {
            return ['status' => 'failed'];
        }
        if (($order['status'] ?? null) !== 'COMPLETED' || ($capture['status'] ?? null) !== 'COMPLETED') {
            return ['status' => 'pending'];
        }
        if (count($order['purchase_units'][0]['payments']['captures']) !== 1 || ! ($capture['final_capture'] ?? false)) {
            throw new InvalidArgumentException('Expected one complete PayPal capture.');
        }
        $value = $capture['amount']['value'] ?? '';
        if (! is_string($value) || ! preg_match('/^(0|[1-9][0-9]{0,10})\.[0-9]{2}$/D', $value)) {
            throw new InvalidArgumentException('Invalid PayPal money amount.');
        }

        return ['status' => 'paid', 'receipt' => ['provider' => 'paypal', 'environment' => $environment,
            'reference' => $capture['id'], 'amount_minor' => (int) str_replace('.', '', $value),
            'currency' => $capture['amount']['currency_code'],
            'occurred_at' => CarbonImmutable::parse($capture['create_time'])->utc()->toIso8601ZuluString()],
            'country' => $order['payment_source']['paypal']['address']['country_code'] ?? ''];
    }

    private function identity(array $order, string $environment, string $purchaseId): void
    {
        $unit = $order['purchase_units'][0] ?? [];
        if (count($order['purchase_units'] ?? []) !== 1 || ($unit['custom_id'] ?? null) !== $purchaseId
            || ($unit['payee']['merchant_id'] ?? null) !== $this->settings->credentials('paypal', $environment)['merchant_id']) {
            throw new InvalidArgumentException('PayPal order or merchant identity mismatch.');
        }
    }

    private function unit(string $environment, string $purchaseId, string $attemptId, int $amount, string $currency): array
    {
        return ['custom_id' => $purchaseId, 'invoice_id' => $attemptId,
            'payee' => ['merchant_id' => $this->settings->credentials('paypal', $environment)['merchant_id']],
            'amount' => ['currency_code' => $currency, 'value' => CreditPackages::money($amount)]];
    }

    public function verifyWebhook(string $environment, string $body, array $headers): array
    {
        $event = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $data = ['webhook_id' => $this->settings->credentials('paypal', $environment)['webhook_id'], 'webhook_event' => $event];
        foreach (['auth_algo', 'cert_url', 'transmission_id', 'transmission_sig', 'transmission_time'] as $name) {
            $value = $headers['paypal-'.str_replace('_', '-', $name)] ?? '';
            if ($value === '') {
                throw new InvalidArgumentException('Missing PayPal webhook signature.');
            }
            $data[$name] = $value;
        }
        $verified = $this->request($environment, 'POST', 'v1/notifications/verify-webhook-signature', $data);
        if (($verified['verification_status'] ?? null) !== 'SUCCESS') {
            throw new InvalidArgumentException('Invalid PayPal webhook signature.');
        }

        return $event;
    }

    public function inspectFinance(object $purchase, string $environment, string $reference, string $type): array
    {
        if ($type !== 'payment') {
            $order = $this->request($environment, 'GET', 'v2/checkout/orders/'.$this->id($reference));
            $this->identity($order, $environment, $purchase->id);
            $capture = $order['purchase_units'][0]['payments']['captures'][0] ?? null;
            if (! $capture) {
                return ['status' => 'pending'];
            }
            $reference = $capture['id'];
        }
        $capture = $this->request($environment, 'GET', 'v2/payments/captures/'.$this->id($reference));
        $orderId = $capture['supplementary_data']['related_ids']['order_id'] ?? ($order['id'] ?? null);
        if (! $orderId) {
            throw new InvalidArgumentException('Capture order identity is unavailable.');
        }
        $order = $this->request($environment, 'GET', 'v2/checkout/orders/'.$this->id($orderId));
        $this->identity($order, $environment, $purchase->id);
        $captures = $order['purchase_units'][0]['payments']['captures'] ?? [];
        if (count($captures) !== 1 || $captures[0]['id'] !== $reference) {
            throw new InvalidArgumentException('Capture identity mismatch.');
        }
        if (! in_array($capture['status'], ['COMPLETED', 'PARTIALLY_REFUNDED', 'REFUNDED'], true)) {
            return ['status' => 'pending'];
        }
        $refunds = [];
        foreach ($order['purchase_units'][0]['payments']['refunds'] ?? [] as $refund) {
            $refunds[] = ['reference' => $refund['id'], 'status' => $refund['status'] === 'COMPLETED' ? 'succeeded' : strtolower($refund['status']),
                'amount_minor' => $this->minor($refund['amount']['value']), 'currency' => $refund['amount']['currency_code'], 'request_id' => $refund['custom_id'] ?? null];
        }
        $refunded = array_sum(array_column(array_filter($refunds, fn (array $refund): bool => $refund['status'] === 'succeeded'), 'amount_minor'));
        if ($capture['status'] === 'REFUNDED') {
            $refunded = $this->minor($capture['amount']['value']);
        }
        if ($capture['status'] === 'PARTIALLY_REFUNDED' && $refunded === 0) {
            throw new InvalidArgumentException('Partial refund evidence is unavailable.');
        }
        $disputes = [];
        $query = ['disputed_transaction_id' => $reference, 'page_size' => 50];
        do {
            $page = $this->request($environment, 'GET', 'v1/customer/disputes', $query);
            foreach ($page['items'] ?? [] as $item) {
                $dispute = $this->request($environment, 'GET', 'v1/customer/disputes/'.$this->id($item['dispute_id']));
                $transactions = array_column($dispute['disputed_transactions'] ?? [], 'seller_transaction_id');
                if (! in_array($reference, $transactions, true)) {
                    throw new InvalidArgumentException('Dispute transaction mismatch.');
                }
                $outcome = $dispute['dispute_outcome']['outcome_code'] ?? '';
                $status = $dispute['status'] !== 'RESOLVED' ? 'active' : match ($outcome) {
                    'RESOLVED_SELLER_FAVOUR', 'CANCELED_BY_BUYER' => 'seller_won',
                    'RESOLVED_BUYER_FAVOUR', 'RESOLVED_WITH_PAYOUT' => 'buyer_won', default => 'active',
                };
                $disputes[] = ['reference' => $dispute['dispute_id'], 'status' => $status,
                    'amount_minor' => $this->minor($dispute['dispute_amount']['value']), 'currency' => $dispute['dispute_amount']['currency_code'],
                    'provider_status' => $dispute['status'], 'outcome' => $outcome, 'refundable' => false];
            }
            $next = collect($page['links'] ?? [])->firstWhere('rel', 'next')['href'] ?? null;
            if ($next) {
                parse_str(parse_url($next, PHP_URL_QUERY) ?: '', $parameters);
                if (empty($parameters['next_page_token']) || count($disputes) >= 1000) {
                    throw new RuntimeException('Dispute pagination requires review.');
                }
                $query['next_page_token'] = $parameters['next_page_token'];
            }
        } while ($next);
        $fee = $capture['seller_receivable_breakdown']['paypal_fee'] ?? null;

        return ['status' => 'captured', 'receipt' => ['provider' => 'paypal', 'environment' => $environment, 'reference' => $reference,
            'amount_minor' => $this->minor($capture['amount']['value']), 'currency' => $capture['amount']['currency_code'],
            'occurred_at' => CarbonImmutable::parse($capture['create_time'])->utc()->toIso8601ZuluString()],
            'fee_minor' => $fee ? $this->minor($fee['value']) : null, 'fee_currency' => $fee['currency_code'] ?? null,
            'country' => $order['payment_source']['paypal']['address']['country_code'] ?? '',
            'refunded_minor' => $refunded, 'refunds' => $refunds, 'disputes' => $disputes];
    }

    public function transactions(string $environment, string $from, string $to, ?string $cursor): array
    {
        $pageNumber = $cursor ? (int) $cursor : 1;
        $page = $this->request($environment, 'GET', 'v1/reporting/transactions', ['start_date' => CarbonImmutable::parse($from, 'UTC')->toIso8601ZuluString(),
            'end_date' => CarbonImmutable::parse($to, 'UTC')->toIso8601ZuluString(), 'fields' => 'transaction_info', 'page_size' => 100, 'page' => $pageNumber]);
        $items = [];
        foreach ($page['transaction_details'] ?? [] as $row) {
            $transaction = $row['transaction_info'];
            if (! in_array($transaction['transaction_status'] ?? '', ['S', 'V'], true) || ! str_starts_with($transaction['transaction_event_code'] ?? '', 'T00')
                || str_starts_with($transaction['transaction_amount']['value'], '-')) {
                continue;
            }
            $items[] = ['reference' => $transaction['transaction_id'], 'purchase_id' => $transaction['custom_field'] ?? null,
                'invoice_id' => $transaction['invoice_id'] ?? null, 'amount_minor' => $this->minor($transaction['transaction_amount']['value']),
                'currency' => $transaction['transaction_amount']['currency_code'], 'occurred_at' => $transaction['transaction_initiation_date']];
        }

        return ['items' => $items, 'next' => $pageNumber < (int) ($page['total_pages'] ?? 1) ? (string) ($pageNumber + 1) : null];
    }

    public function refund(object $state, object $request): array
    {
        return $this->request($state->environment, 'POST', 'v2/payments/captures/'.$this->id($state->reference).'/refund',
            ['amount' => ['value' => CreditPackages::money($request->amount_minor), 'currency_code' => $state->currency],
                'custom_id' => $request->id], 'refund:'.$request->id);
    }

    public function inspectRefund(object $state, string $reference): array
    {
        $refund = $this->request($state->environment, 'GET', 'v2/payments/refunds/'.$this->id($reference));
        $parent = collect($refund['links'] ?? [])->firstWhere('rel', 'up')['href'] ?? '';
        if (basename(parse_url($parent, PHP_URL_PATH) ?: '') !== $state->reference || $refund['amount']['currency_code'] !== $state->currency) {
            throw new InvalidArgumentException('Refund identity mismatch.');
        }

        return ['reference' => $refund['id'], 'status' => $refund['status'] === 'COMPLETED' ? 'succeeded' : strtolower($refund['status']),
            'amount_minor' => $this->minor($refund['amount']['value'])];
    }

    private function minor(string $value): int
    {
        if (! preg_match('/^(0|[1-9][0-9]{0,10})\.[0-9]{2}$/D', $value)) {
            throw new InvalidArgumentException('Invalid provider amount.');
        }

        return (int) str_replace('.', '', $value);
    }

    private function request(string $environment, string $verb, string $path, array $data = [], ?string $key = null, bool $allowDecline = false): array
    {
        $credentials = $this->settings->credentials('paypal', $environment);
        $base = $environment === 'live' ? 'https://api-m.paypal.com/' : 'https://api-m.sandbox.paypal.com/';
        $auth = Http::withBasicAuth($credentials['client_id'], $credentials['client_secret'])->asForm()->acceptJson()
            ->connectTimeout(5)->timeout(20)->post($base.'v1/oauth2/token', ['grant_type' => 'client_credentials']);
        if (! $auth->successful() || ! is_string($auth->json('access_token'))) {
            throw new RuntimeException('PayPal authentication did not complete.');
        }
        $http = Http::withToken($auth->json('access_token'))->acceptJson()->connectTimeout(5)->timeout(20)
            ->withHeaders(['Prefer' => 'return=representation', ...($key ? ['PayPal-Request-Id' => substr(hash('sha256', $key), 0, 38)] : [])]);
        $response = $verb === 'GET' ? $http->get($base.$path, $data) : $http->withBody(json_encode($data ?: new \stdClass, JSON_THROW_ON_ERROR), 'application/json')->post($base.$path);
        if ($allowDecline && $response->status() === 422 && in_array($response->json('details.0.issue'), ['INSTRUMENT_DECLINED', 'PAYER_CANNOT_PAY', 'PAYMENT_DENIED'], true)) {
            return ['_declined' => true];
        }
        if (! $response->successful() || ! is_array($response->json())) {
            throw new RuntimeException('PayPal request did not complete. HTTP '.$response->status());
        }

        return $response->json();
    }

    private function id(string $id): string
    {
        if (! preg_match('/^[A-Za-z0-9_-]+$/D', $id)) {
            throw new InvalidArgumentException('Invalid provider object identifier.');
        }

        return $id;
    }
}
