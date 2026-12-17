<?php

use App\Domain\Commercial\CommercialSettings;
use App\Domain\Commercial\CreditLedger;
use App\Domain\Commercial\CreditPackages;
use App\Domain\Commercial\DocumentAcceptance;
use App\Domain\Commercial\Payments\PaymentProcessing;
use App\Domain\Commercial\Payments\ProviderSettings;
use App\Domain\Commercial\RecurringSubscriptions;
use App\Jobs\ProcessCommercialPayment;
use App\Jobs\ReconcileCommercialFinance;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as OutboundRequest;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function (): void {
    Queue::fake([ReconcileCommercialFinance::class]);
});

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

it('issues a one-time purchase only after provider confirmation and ignores duplicate callbacks', function (string $provider): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    Notification::fake();
    $user = paymentBuyer($provider);
    $state = $provider === 'stripe' ? stripeFixture() : paypalFixture();
    $state->authorized = false;
    $payments = app(PaymentProcessing::class);
    $input = paymentInput('one_time', $provider);
    $checkout = $payments->prepare($user, $input, ['channel' => 'web']);
    $payments->processCheckout($checkout->id);
    $payments->processCheckout($checkout->id);
    expect(app(CreditLedger::class)->balance($user))->toBe(0);
    expect($payments->prepare($user, $input, [])->id)->toBe($checkout->id);
    $state->authorized = true;

    $payments->processCheckout($checkout->id);
    $payments->processCheckout($checkout->id);

    expect(app(CreditLedger::class)->balance($user))->toBe(750);
    $this->assertDatabaseCount('commercial_credit_entries', 1);
    $this->assertDatabaseHas('commercial_credit_lots', ['provider' => $provider, 'environment' => 'sandbox', 'origin' => 'one_time_purchase']);
    expect(app(RecurringSubscriptions::class)->current($user))->toBeNull();
    $this->actingAs($user)->get(route('payments.show', $checkout->id))->assertOk()->assertSee('Payment confirmed')->assertSee('750');
})->with(['stripe', 'paypal']);

it('authorizes recurring payments without issuing credits and buys only after a confirmed capture', function (string $provider): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    Notification::fake();
    $user = paymentBuyer($provider);
    $state = $provider === 'stripe' ? stripeFixture() : paypalFixture();
    $checkout = authorizePayment($user, $provider);
    expect(app(CreditLedger::class)->balance($user))->toBe(0);
    expect(app(RecurringSubscriptions::class)->current($user)->status)->toBe('pending');

    settlePaymentAttempt($checkout->purchase_id);
    settlePaymentAttempt($checkout->purchase_id);

    expect(app(CreditLedger::class)->balance($user))->toBe(750);
    expect($state->charges)->toBe(1);
    expect(app(RecurringSubscriptions::class)->current($user)->next_renewal_at)->toBe('2027-02-28 12:00:00');
    $this->assertDatabaseCount('commercial_payment_agreements', 1);
    $this->assertDatabaseHas('commercial_credit_lots', ['origin' => 'recurring_purchase', 'amount_minor' => 920]);
})->with(['stripe', 'paypal']);

it('keeps return pages read-only and blocks cross-account status requests', function (): void {
    $this->freezeTime();
    $user = paymentBuyer();
    stripeFixture();
    $checkout = app(PaymentProcessing::class)->prepare($user, paymentInput(), []);

    $this->actingAs($user)->get(route('payments.show', $checkout->id).'?payment_status=paid&amount_minor=1000')->assertOk()->assertSee('Awaiting payment confirmation');
    $this->actingAs(User::factory()->create())->get(route('payments.show', $checkout->id))->assertNotFound();
    $this->post(route('payments.refresh', $checkout->id))->assertNotFound();
    Http::assertNothingSent();
    expect(app(CreditLedger::class)->balance($user))->toBe(0);
});

it('rejects invalid signatures and wrong environments before any credit issuance', function (string $variant): void {
    $this->freezeTime();
    paymentBuyer();
    $body = json_encode(['id' => 'evt_fixture', 'livemode' => $variant === 'environment', 'data' => ['object' => ['id' => 'cs_fixture']]]);
    $timestamp = now()->timestamp - ($variant === 'expired' ? 301 : 0);
    $signature = hash_hmac('sha256', $timestamp.'.'.$body, $variant === 'signature' ? 'wrong' : 'whsec_fixture');

    $this->call('POST', '/api/payments/webhooks/stripe/sandbox', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.$signature], $body)->assertBadRequest();
    $this->assertDatabaseCount('commercial_payment_webhooks', 0);
    $this->assertDatabaseCount('commercial_credit_entries', 0);
})->with(['signature', 'expired', 'environment']);

it('deduplicates signed webhooks and queues fresh provider checks even when events arrive out of order', function (): void {
    $this->freezeTime();
    $user = paymentBuyer();
    stripeFixture();
    $checkout = app(PaymentProcessing::class)->prepare($user, paymentInput(), []);
    app(PaymentProcessing::class)->processCheckout($checkout->id);
    Queue::fake([ProcessCommercialPayment::class, ReconcileCommercialFinance::class]);
    foreach (['payment_intent.succeeded', 'payment_intent.succeeded', 'payment_intent.payment_failed'] as $type) {
        $body = json_encode(['id' => 'evt_'.str_replace('.', '_', $type), 'type' => $type, 'livemode' => false,
            'data' => ['object' => ['id' => 'pi_fixture', 'metadata' => ['checkout_id' => $checkout->id]]]]);
        $signature = hash_hmac('sha256', now()->timestamp.'.'.$body, 'whsec_fixture');
        $this->call('POST', '/api/payments/webhooks/stripe/sandbox', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => 't='.now()->timestamp.',v1='.$signature], $body)->assertOk();
    }
    Queue::assertPushed(ProcessCommercialPayment::class, fn ($job): bool => $job->id === $checkout->id && $job->queue === 'commercial');
    $this->assertDatabaseCount('commercial_payment_webhooks', 2);
    expect(app(CreditLedger::class)->balance($user))->toBe(0);
});

it('authenticates PayPal callbacks against the configured webhook and sandbox API', function (): void {
    $this->freezeTime();
    paymentBuyer('paypal');
    $state = paypalFixture();
    $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_PAYPAL_AUTH_ALGO' => 'SHA256withRSA', 'HTTP_PAYPAL_CERT_URL' => 'https://api.paypal.com/cert',
        'HTTP_PAYPAL_TRANSMISSION_ID' => 'TX', 'HTTP_PAYPAL_TRANSMISSION_SIG' => 'SIG', 'HTTP_PAYPAL_TRANSMISSION_TIME' => now()->toIso8601ZuluString()];
    $body = json_encode(['id' => 'WH_EVENT', 'resource' => ['id' => 'CAPTURE']]);
    $state->validSignature = false;
    $this->call('POST', '/api/payments/webhooks/paypal/sandbox', [], [], [], $headers, $body)->assertBadRequest();
    $state->validSignature = true;
    $this->call('POST', '/api/payments/webhooks/paypal/sandbox', [], [], [], $headers, $body)->assertOk();

    $this->assertDatabaseCount('commercial_payment_webhooks', 1);
    Http::assertSent(fn (OutboundRequest $request): bool => $request->url() === 'https://api-m.sandbox.paypal.com/v1/notifications/verify-webhook-signature' && $request['webhook_id'] === 'WH_fixture');
});

it('recovers missed callbacks with the scheduled commercial job', function (): void {
    $this->freezeTime();
    Notification::fake();
    $user = paymentBuyer();
    stripeFixture();
    $checkout = app(PaymentProcessing::class)->prepare($user, paymentInput(), []);
    app(PaymentProcessing::class)->processCheckout($checkout->id);
    Queue::fake([ProcessCommercialPayment::class, ReconcileCommercialFinance::class]);

    $this->artisan('trademinator:commercial-payments')->assertSuccessful();
    Queue::assertPushed(ProcessCommercialPayment::class, fn ($job): bool => $job->id === $checkout->id);
    (new ProcessCommercialPayment('checkout', $checkout->id))->handle(app(PaymentProcessing::class));
    expect(app(CreditLedger::class)->balance($user))->toBe(750);
});

it('retries failed renewals on days one three and seven then suspends billing without spending existing credits', function (string $provider): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    Notification::fake();
    $user = paymentBuyer($provider);
    $state = $provider === 'stripe' ? stripeFixture() : paypalFixture();
    $checkout = authorizePayment($user, $provider);
    settlePaymentAttempt($checkout->purchase_id);
    Queue::fake([ProcessCommercialPayment::class, ReconcileCommercialFinance::class]);
    $state->fail = true;
    $payments = app(PaymentProcessing::class);
    $this->travelTo('2027-02-28 12:00 UTC');
    dispatchPaymentWork();
    $renewal = DB::table('commercial_credit_purchases')->where('kind', 'renewal')->first();
    settlePaymentAttempt($renewal->id);
    expect(DB::table('commercial_payment_attempts')->where('purchase_id', $renewal->id)->value('next_attempt_at'))->toBe('2027-03-01 12:00:00');
    foreach (['2027-03-01 11:59:59 UTC' => 1, '2027-03-01 12:00 UTC' => 2, '2027-03-03 12:00 UTC' => 3, '2027-03-07 12:00 UTC' => 4] as $time => $attempts) {
        $this->travelTo($time);
        dispatchPaymentWork();
        dispatchPaymentWork();
        expect(DB::table('commercial_payment_attempts')->where('purchase_id', $renewal->id)->count())->toBe($attempts);
        settlePaymentAttempt($renewal->id);
    }

    expect(app(RecurringSubscriptions::class)->current($user)->status)->toBe('suspended');
    expect(app(CreditLedger::class)->balance($user))->toBe(750);
    expect($state->charges)->toBe(5);
    Queue::assertPushed(ProcessCommercialPayment::class);
})->with(['stripe', 'paypal']);

it('preserves the original anniversary after a successful late renewal', function (): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    Notification::fake();
    $user = paymentBuyer();
    $state = stripeFixture();
    $checkout = authorizePayment($user);
    settlePaymentAttempt($checkout->purchase_id);
    Queue::fake([ProcessCommercialPayment::class, ReconcileCommercialFinance::class]);
    $state->fail = true;
    $this->travelTo('2027-02-28 12:00 UTC');
    dispatchPaymentWork();
    $renewal = DB::table('commercial_credit_purchases')->where('kind', 'renewal')->first();
    settlePaymentAttempt($renewal->id);
    $state->fail = false;
    $this->travelTo('2027-03-01 12:00 UTC');
    dispatchPaymentWork();
    settlePaymentAttempt($renewal->id);

    expect(app(RecurringSubscriptions::class)->current($user)->next_renewal_at)->toBe('2027-03-31 12:00:00');
    expect(app(CreditLedger::class)->balance($user))->toBe(1500);
});

it('requires a new authorization when changing providers and preserves credits and anniversary', function (): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    Notification::fake();
    $user = paymentBuyer();
    stripeFixture();
    $checkout = authorizePayment($user);
    settlePaymentAttempt($checkout->purchase_id);
    $before = app(RecurringSubscriptions::class)->current($user);
    app(ProviderSettings::class)->update('paypal', 'sandbox', ['enabled' => true, 'recurring_enabled' => true, 'currencies' => ['USD'],
        'client_id' => 'client', 'client_secret' => 'secret', 'webhook_id' => 'webhook', 'merchant_id' => 'MERCHANT'], $user->getKey());
    $state = paypalFixture();
    $switch = authorizePayment($user, 'paypal', 'switch');

    expect($switch->status)->toBe('completed');
    expect(app(RecurringSubscriptions::class)->current($user))->toEqual($before);
    expect(app(CreditLedger::class)->balance($user))->toBe(750);
    expect($state->charges)->toBe(0);
    $this->assertDatabaseHas('commercial_payment_agreements', ['user_id' => $user->getKey(), 'provider' => 'paypal']);
    $this->assertDatabaseCount('commercial_payment_agreements', 1);
});

it('never charges sandbox authorizations with live keys after a mode switch', function (): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    Notification::fake();
    $user = paymentBuyer();
    $state = stripeFixture();
    $checkout = authorizePayment($user);
    settlePaymentAttempt($checkout->purchase_id);
    app(ProviderSettings::class)->update('stripe', 'live', ['enabled' => true, 'recurring_enabled' => true, 'currencies' => ['USD'],
        'secret_key' => 'sk_live_fixture', 'webhook_secret' => 'whsec_live'], $user->getKey());
    $this->travelTo('2027-02-28 12:00 UTC');
    Queue::fake([ProcessCommercialPayment::class, ReconcileCommercialFinance::class]);

    dispatchPaymentWork();
    expect($state->charges)->toBe(1);
    $this->assertDatabaseCount('commercial_payment_attempts', 1);
    expect(app(CreditLedger::class)->balance($user))->toBe(750);
    expect(app(ProviderSettings::class)->credentials('stripe', 'sandbox')['secret_key'])->toBe('sk_test_fixture');
});

it('rejects late setup approval after cancellation without creating an agreement or resurrecting the subscription', function (): void {
    $this->freezeTime();
    $user = paymentBuyer();
    stripeFixture();
    $payments = app(PaymentProcessing::class);
    $checkout = $payments->prepare($user, paymentInput('initial'), []);
    $payments->processCheckout($checkout->id);
    app(RecurringSubscriptions::class)->cancel($user);

    $payments->processCheckout($checkout->id);
    expect(app(RecurringSubscriptions::class)->current($user)->status)->toBe('cancelled');
    $this->assertDatabaseCount('commercial_payment_agreements', 0);
    expect(app(CreditLedger::class)->balance($user))->toBe(0);
});

it('stops prepared charges and retries immediately after pause or cancellation', function (string $action): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    Notification::fake();
    $user = paymentBuyer();
    $state = stripeFixture();
    $checkout = authorizePayment($user);
    settlePaymentAttempt($checkout->purchase_id);
    Queue::fake([ProcessCommercialPayment::class, ReconcileCommercialFinance::class]);
    $this->travelTo('2027-02-28 12:00 UTC');
    dispatchPaymentWork();
    $renewal = DB::table('commercial_credit_purchases')->where('kind', 'renewal')->first();
    app(RecurringSubscriptions::class)->{$action}($user);

    settlePaymentAttempt($renewal->id);
    expect($state->charges)->toBe(1);
    expect(app(CreditLedger::class)->balance($user))->toBe(750);
    $this->assertDatabaseHas('commercial_payment_attempts', ['purchase_id' => $renewal->id, 'status' => 'cancelled']);
})->with(['pause', 'cancel']);

it('holds amount and merchant mismatches for review without issuing credits', function (string $provider): void {
    $this->freezeTime();
    $user = paymentBuyer($provider);
    $state = $provider === 'stripe' ? stripeFixture() : paypalFixture();
    $state->wrongAmount = true;
    $state->wrongMerchant = true;
    $payments = app(PaymentProcessing::class);
    $checkout = $payments->prepare($user, paymentInput('one_time', $provider), []);
    $payments->processCheckout($checkout->id);

    $payments->processCheckout($checkout->id);
    expect($payments->checkout($checkout->id)->status)->toBe('review');
    expect(app(CreditLedger::class)->balance($user))->toBe(0);
})->with(['stripe', 'paypal']);

it('does not turn a pending provider payment into a new retry or duplicate charge', function (): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    $user = paymentBuyer();
    $state = stripeFixture();
    $state->pending = true;
    $checkout = authorizePayment($user);
    settlePaymentAttempt($checkout->purchase_id);
    $this->travelTo('2027-02-01 12:00 UTC');
    Queue::fake([ProcessCommercialPayment::class, ReconcileCommercialFinance::class]);
    dispatchPaymentWork();
    settlePaymentAttempt($checkout->purchase_id);

    expect($state->charges)->toBe(1);
    $this->assertDatabaseCount('commercial_payment_attempts', 1);
    expect(app(CreditLedger::class)->balance($user))->toBe(0);
});

it('stores credentials encrypted and omits their values from settings and audit responses', function (): void {
    $user = paymentBuyer();
    $row = DB::table('commercial_payment_providers')->first();
    expect($row->credentials)->not->toContain('sk_test_fixture');
    expect(json_decode(Crypt::decryptString($row->credentials), true)['secret_key'])->toBe('sk_test_fixture');
    expect(DB::table('commercial_audit')->orderByDesc('revision')->value('details'))->not->toContain('sk_test_fixture');
    expect(app(ProviderSettings::class)->choices('USD')[0])->toHaveKeys(['provider', 'environment', 'recurring'])->not->toHaveKey('credentials');
});

it('rejects altered checkout price and missing consent before any provider request', function (): void {
    $user = paymentBuyer();
    stripeFixture();
    $input = paymentInput();
    $this->actingAs($user)->post(route('payments.store'), [...$input, 'confirm' => '0'])->assertSessionHasErrors('confirm');
    $this->post(route('payments.store'), [...$input, 'amount_minor' => 1])->assertSessionHasErrors('purchase');
    $this->assertDatabaseCount('commercial_credit_purchases', 0);
    Http::assertNothingSent();
});

it('does not expose checkout creation or provider settings to unauthenticated users', function (): void {
    $this->post(route('payments.store'), paymentInput())->assertRedirect(route('login'));
    $this->get(route('owner.commercial.providers.index'))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get(route('owner.commercial.providers.index'))->assertForbidden();
});

it('renders checkout choices and creates the same hosted checkout on a repeated form submission', function (): void {
    $this->freezeTime();
    $user = paymentBuyer();
    stripeFixture();
    $input = paymentInput();
    $this->actingAs($user)->get('/subscribe/starter')->assertOk()->assertSee('Continue to payment')->assertSee('Test payment');
    $first = $this->post(route('payments.store'), $input)->assertRedirect();
    $second = $this->post(route('payments.store'), $input)->assertRedirect();

    $this->assertDatabaseCount('commercial_payment_checkouts', 1);
    $this->assertDatabaseCount('commercial_credit_purchases', 1);
    expect($first->headers->get('Location'))->toStartWith('https://checkout.stripe.com/');
    expect(app(CreditLedger::class)->balance($user))->toBe(750);
});

it('prevents a second recurring agreement while authorization is pending', function (): void {
    $user = paymentBuyer();
    $payments = app(PaymentProcessing::class);
    $payments->prepare($user, paymentInput('initial'), []);

    expect(fn () => $payments->prepare($user, paymentInput('initial'), []))->toThrow(InvalidArgumentException::class);
    $this->assertDatabaseCount('commercial_recurring_subscriptions', 1);
    $this->assertDatabaseCount('commercial_payment_checkouts', 1);
});

it('makes a new discounted purchase and anniversary after an authorized resumption', function (string $provider): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    Notification::fake();
    $user = paymentBuyer($provider);
    $provider === 'stripe' ? stripeFixture() : paypalFixture();
    $first = authorizePayment($user, $provider);
    settlePaymentAttempt($first->purchase_id);
    app(RecurringSubscriptions::class)->pause($user);
    $this->travelTo('2027-02-05 10:00 UTC');
    $resume = authorizePayment($user, $provider, 'resume');
    settlePaymentAttempt($resume->purchase_id);

    expect(app(RecurringSubscriptions::class)->current($user)->next_renewal_at)->toBe('2027-03-05 10:00:00');
    expect(app(CreditLedger::class)->balance($user))->toBe(1500);
    $this->assertDatabaseCount('commercial_payment_agreements', 1);
    $this->assertDatabaseHas('commercial_credit_purchases', ['id' => $resume->purchase_id, 'amount_minor' => 920, 'status' => 'confirmed']);
})->with(['stripe', 'paypal']);

it('uses the next-renewal package price without an immediate or prorated charge', function (): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    Notification::fake();
    $user = paymentBuyer();
    $state = stripeFixture();
    $first = authorizePayment($user);
    settlePaymentAttempt($first->purchase_id);
    app(RecurringSubscriptions::class)->schedule($user, 'business');
    expect($state->charges)->toBe(1);
    Queue::fake([ProcessCommercialPayment::class, ReconcileCommercialFinance::class]);
    $this->travelTo('2027-02-28 12:00 UTC');
    dispatchPaymentWork();
    $renewal = DB::table('commercial_credit_purchases')->where('kind', 'renewal')->first();
    settlePaymentAttempt($renewal->id);

    expect((int) $renewal->amount_minor)->toBe(46000);
    expect(app(CreditLedger::class)->balance($user))->toBe(38250);
    expect($state->charges)->toBe(2);
});

it('recovers a late successful payment before attempting another renewal charge', function (): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    Notification::fake();
    $user = paymentBuyer();
    $state = stripeFixture();
    $first = authorizePayment($user);
    settlePaymentAttempt($first->purchase_id);
    Queue::fake([ProcessCommercialPayment::class, ReconcileCommercialFinance::class]);
    $this->travelTo('2027-02-28 12:00 UTC');
    dispatchPaymentWork();
    $renewal = DB::table('commercial_credit_purchases')->where('kind', 'renewal')->first();
    $state->fail = true;
    settlePaymentAttempt($renewal->id);
    $state->fail = false;
    $this->travelTo('2027-03-01 12:00 UTC');

    dispatchPaymentWork();
    expect($state->charges)->toBe(2);
    expect(app(CreditLedger::class)->balance($user))->toBe(1500);
    expect(DB::table('commercial_payment_attempts')->where('purchase_id', $renewal->id)->count())->toBe(1);
});

it('retains a provider reference when a captured amount does not match the purchase', function (): void {
    $this->freezeTime();
    $user = paymentBuyer();
    $state = stripeFixture();
    $checkout = authorizePayment($user);
    $state->wrongAmount = true;

    settlePaymentAttempt($checkout->purchase_id);
    $attempt = DB::table('commercial_payment_attempts')->where('purchase_id', $checkout->purchase_id)->first();
    expect($attempt->status)->toBe('review');
    expect($attempt->remote_id)->toStartWith('pi_attempt_');
    expect(app(CreditLedger::class)->balance($user))->toBe(0);
});

it('does not retry an unknown charge outcome after its safe idempotency window', function (): void {
    $this->travelTo('2027-01-01 12:00 UTC');
    $user = paymentBuyer();
    $state = stripeFixture();
    $checkout = authorizePayment($user);
    $state->timeout = true;
    expect(fn () => settlePaymentAttempt($checkout->purchase_id))->toThrow(ConnectionException::class);
    $state->timeout = false;
    $this->travelTo('2027-01-01 12:11 UTC');

    settlePaymentAttempt($checkout->purchase_id);
    $this->assertDatabaseHas('commercial_payment_attempts', ['purchase_id' => $checkout->purchase_id, 'status' => 'review', 'review_reason' => 'charge_outcome_unknown']);
    expect($state->charges)->toBe(0);
    expect(app(CreditLedger::class)->balance($user))->toBe(0);
});

it('protects provider settings with owner access and password confirmation without flashing secrets', function (): void {
    $owner = paymentBuyer();
    config(['operations.owner_uuid' => $owner->getKey()]);
    $this->actingAs($owner)->get(route('owner.commercial.providers.index'))->assertRedirect(route('password.confirm'));
    $this->withSession(['auth.password_confirmed_at' => time()])->get(route('owner.commercial.providers.index'))
        ->assertOk()->assertSee('PayPal')->assertDontSee('sk_test_fixture')->assertDontSee('whsec_fixture');
    $input = ['revision' => app(CommercialSettings::class)->current()->revision, 'enabled' => 1, 'recurring_enabled' => 1,
        'currencies' => ['USD'], 'secret_key' => 'sk_live_secret', 'webhook_secret' => 'whsec_changed'];

    $this->put(route('owner.commercial.providers.update', ['stripe', 'sandbox']), $input)
        ->assertSessionHasErrors('provider')->assertSessionMissing('_old_input.secret_key')->assertSessionMissing('_old_input.webhook_secret');
    expect(app(ProviderSettings::class)->credentials('stripe', 'sandbox')['secret_key'])->toBe('sk_test_fixture');
    $this->put(route('owner.commercial.providers.update', ['stripe', 'sandbox']), [...$input, 'secret_key' => '', 'webhook_secret' => ''])
        ->assertSessionHasNoErrors()->assertRedirect(route('owner.commercial.providers.index'));
});

it('does not accept a stale sandbox purchase confirmation after the owner enables live mode', function (): void {
    $user = paymentBuyer();
    $input = paymentInput('initial');
    app(ProviderSettings::class)->update('stripe', 'live', ['enabled' => true, 'recurring_enabled' => true, 'currencies' => ['USD'],
        'secret_key' => 'sk_live_fixture', 'webhook_secret' => 'whsec_live'], $user->getKey());

    $this->actingAs($user)->post(route('payments.store'), $input)->assertSessionHasErrors('purchase');
    $this->assertDatabaseCount('commercial_credit_purchases', 0);
    Http::assertNothingSent();
});
