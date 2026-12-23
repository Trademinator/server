<?php

use App\Domain\Commercial\CreditPackages;
use App\Domain\Commercial\DocumentAcceptance;
use App\Domain\Commercial\Payments\PaymentProcessing;
use App\Domain\Commercial\Payments\ProviderSettings;
use App\Jobs\ProcessCommercialPayment;
use App\Models\User;
use Illuminate\Http\Client\Request as OutboundRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

function paymentBuyer(string $provider = 'stripe', string $environment = 'sandbox'): User
{
    DB::table('commercial_credit_packages')->update(['purchasable' => true]);
    $user = User::factory()->create();
    app(ProviderSettings::class)->update($provider, $environment, [
        'enabled' => true, 'recurring_enabled' => true, 'currencies' => ['USD', 'CAD'],
        'secret_key' => 'sk_'.($environment === 'sandbox' ? 'test' : 'live').'_fixture', 'webhook_secret' => 'whsec_fixture',
        'client_id' => 'client_fixture', 'client_secret' => 'secret_fixture', 'merchant_id' => 'MERCHANT', 'webhook_id' => 'WH_fixture',
    ], $user->getKey());

    return $user;
}

function paymentInput(string $kind = 'one_time', string $provider = 'stripe', string $environment = 'sandbox'): array
{
    $price = app(CreditPackages::class)->current('starter', false);

    return ['request_id' => (string) Str::uuid7(), 'package' => 'starter', 'price_id' => $price->id,
        'amount_minor' => $kind === 'one_time' ? 1000 : 920, 'currency' => 'USD', 'kind' => $kind,
        'provider' => $provider, 'environment' => $environment, 'confirm' => '1',
        'accept' => collect(DocumentAcceptance::DOCUMENTS)->map(fn ($body) => hash('sha256', $body))->all()];
}

function stripeFixture(): object
{
    $state = (object) ['sessions' => [], 'intents' => [], 'authorized' => true, 'paid' => true, 'fail' => false,
        'pending' => false, 'wrongAmount' => false, 'live' => false, 'charges' => 0, 'timeout' => false];
    Http::fake(['api.stripe.com/*' => function (OutboundRequest $request) use ($state) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        $data = $request->data();
        if ($path === '/v1/customers') {
            return Http::response(['id' => 'cus_fixture']);
        }
        if ($path === '/v1/checkout/sessions' && $request->method() === 'POST') {
            $id = 'cs_'.str_replace('-', '', $data['client_reference_id']);
            $state->sessions[$id] = $data;

            return Http::response(['id' => $id, 'url' => 'https://checkout.stripe.com/c/pay/'.$id, 'livemode' => $state->live]);
        }
        if (str_starts_with($path, '/v1/checkout/sessions/')) {
            $id = basename($path);
            $session = $state->sessions[$id];
            $pi = 'pi_'.$id;
            $state->intents[$pi] = ['id' => $pi, 'metadata' => $session['metadata'], 'currency' => 'usd', 'amount' => 1000];

            return Http::response([...$session, 'id' => $id, 'livemode' => $state->live, 'status' => $state->authorized ? 'complete' : 'open',
                'payment_status' => $state->paid ? 'paid' : 'unpaid', 'payment_intent' => $pi, 'setup_intent' => 'seti_'.$id]);
        }
        if (str_starts_with($path, '/v1/setup_intents/')) {
            $id = substr(basename($path), 5);

            return Http::response(['id' => 'seti_'.$id, 'status' => 'succeeded', 'usage' => 'off_session', 'customer' => 'cus_fixture',
                'payment_method' => 'pm_fixture', 'metadata' => $state->sessions[$id]['metadata'], 'livemode' => $state->live]);
        }
        if ($path === '/v1/payment_methods/pm_fixture') {
            return Http::response(['id' => 'pm_fixture', 'customer' => 'cus_fixture', 'billing_details' => ['address' => ['country' => 'CA']]]);
        }
        if (str_ends_with($path, '/cancel')) {
            return Http::response(['id' => explode('/', $path)[3], 'status' => 'canceled']);
        }
        if ($path === '/v1/payment_intents' && $request->method() === 'POST') {
            if ($state->timeout) {
                return Http::failedConnection();
            }
            $id = 'pi_attempt_'.substr(hash('sha256', $request->header('Idempotency-Key')[0]), 0, 16);
            $state->charges++;
            $state->intents[$id] = [...$data, 'id' => $id];
        } elseif (str_starts_with($path, '/v1/payment_intents/')) {
            $id = basename($path);
        } else {
            throw new RuntimeException('Unexpected fixture request: '.$request->method().' '.$request->url());
        }
        $intent = $state->intents[$id];
        $amount = $state->wrongAmount ? 1 : (int) $intent['amount'];

        return Http::response([...$intent, 'livemode' => $state->live, 'status' => $state->fail ? 'requires_payment_method' : ($state->pending ? 'processing' : 'succeeded'),
            'amount_received' => $amount, 'latest_charge' => ['id' => 'ch_'.$id, 'created' => now('UTC')->timestamp,
                'paid' => true, 'captured' => true, 'refunded' => false, 'amount_refunded' => 0, 'amount_captured' => $amount]]);
    }]);

    return $state;
}

function paypalFixture(): object
{
    $state = (object) ['orders' => [], 'setups' => [], 'authorized' => true, 'paid' => true, 'fail' => false, 'validSignature' => true,
        'wrongMerchant' => false, 'charges' => 0];
    Http::fake(['api-m.sandbox.paypal.com/*' => function (OutboundRequest $request) use ($state) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        $data = $request->data();
        if ($path === '/v1/oauth2/token') {
            return Http::response(['access_token' => 'fixture-token']);
        }
        if ($path === '/v1/notifications/verify-webhook-signature') {
            return Http::response(['verification_status' => $state->validSignature ? 'SUCCESS' : 'FAILURE']);
        }
        if ($path === '/v3/vault/setup-tokens') {
            $id = 'SETUP_'.count($state->setups);
            $state->setups[$id] = $data;

            return Http::response(['id' => $id, 'status' => 'PAYER_ACTION_REQUIRED', 'customer' => ['id' => 'CUSTOMER'],
                'links' => [['rel' => 'approve', 'href' => 'https://www.sandbox.paypal.com/approve/'.$id]]]);
        }
        if (str_starts_with($path, '/v3/vault/setup-tokens/')) {
            return Http::response(['id' => basename($path), 'status' => $state->authorized ? 'APPROVED' : 'PAYER_ACTION_REQUIRED', 'customer' => ['id' => 'CUSTOMER']]);
        }
        if ($path === '/v3/vault/payment-tokens') {
            return Http::response(['id' => 'TOKEN', 'customer' => ['id' => 'CUSTOMER']]);
        }
        if ($path === '/v2/checkout/orders' && $request->method() === 'POST') {
            if ($state->fail && isset($data['payment_source']['paypal']['vault_id'])) {
                $state->charges++;

                return Http::response(['details' => [['issue' => 'INSTRUMENT_DECLINED']]], 422);
            }
            $id = 'ORDER_'.substr(hash('sha256', $request->header('PayPal-Request-Id')[0]), 0, 10);
            $state->orders[$id] = $data;
            if (! isset($data['payment_source']['paypal']['vault_id'])) {
                return Http::response(['id' => $id, 'links' => [['rel' => 'payer-action', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token='.$id]]]);
            }
            $state->charges++;
        } elseif (str_starts_with($path, '/v2/checkout/orders/')) {
            $id = explode('/', $path)[4];
            if (str_ends_with($path, '/capture')) {
                $state->orders[$id]['captured'] = true;
                $state->charges++;
            }
        } else {
            throw new RuntimeException('Unexpected fixture request: '.$request->method().' '.$request->url());
        }
        $order = $state->orders[$id];
        $unit = $order['purchase_units'][0];
        if ($state->wrongMerchant) {
            $unit['payee']['merchant_id'] = 'OTHER';
        }
        $paid = $state->paid && (isset($order['payment_source']['paypal']['vault_id']) || ($order['captured'] ?? false));
        if ($paid) {
            $unit['payments'] = ['captures' => [['id' => 'CAPTURE_'.$id, 'status' => 'COMPLETED', 'final_capture' => true,
                'amount' => $unit['amount'], 'create_time' => now('UTC')->toIso8601ZuluString()]]];
        }

        return Http::response(['id' => $id, 'status' => $paid ? 'COMPLETED' : ($state->authorized ? 'APPROVED' : 'CREATED'), 'purchase_units' => [$unit]]);
    }]);

    return $state;
}

function authorizePayment(User $user, string $provider = 'stripe', string $kind = 'initial'): object
{
    $payments = app(PaymentProcessing::class);
    $checkout = $payments->prepare($user, paymentInput($kind, $provider), ['channel' => 'test']);
    $payments->processCheckout($checkout->id);
    $payments->processCheckout($checkout->id);

    return $payments->checkout($checkout->id);
}

function settlePaymentAttempt(string $purchaseId): void
{
    $attempt = DB::table('commercial_payment_attempts')->where('purchase_id', $purchaseId)->orderByDesc('number')->first();
    app(PaymentProcessing::class)->processAttempt($attempt->id);
    app(PaymentProcessing::class)->processAttempt($attempt->id);
}

function dispatchPaymentWork(): void
{
    app(PaymentProcessing::class)->dispatchDue();
    Queue::pushed(ProcessCommercialPayment::class, fn ($job): bool => $job->kind === 'retry')
        ->each(fn (ProcessCommercialPayment $job) => $job->handle(app(PaymentProcessing::class)));
}
