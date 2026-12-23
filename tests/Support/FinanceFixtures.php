<?php

use App\Domain\Commercial\CreditPackages;
use App\Domain\Commercial\Payments\ProviderSettings;
use App\Domain\Commercial\RecurringSubscriptions;
use App\Models\User;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as OutboundRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

function financeUser(string $provider = 'stripe'): User
{
    $user = User::factory()->create();
    DB::table('commercial_credit_packages')->update(['purchasable' => true]);
    app(ProviderSettings::class)->update($provider, 'sandbox', ['enabled' => true, 'recurring_enabled' => true, 'currencies' => ['USD'],
        'secret_key' => 'sk_test_finance', 'webhook_secret' => 'whsec_finance', 'client_id' => 'finance',
        'client_secret' => 'finance-secret', 'merchant_id' => 'MERCHANT', 'webhook_id' => 'WH_finance'], $user->getKey());

    return $user;
}

function financePurchase(User $user, string $provider = 'stripe'): object
{
    $purchase = app(RecurringSubscriptions::class)->oneTime($user, 'starter', 'USD');
    $receipt = ['provider' => $provider, 'environment' => 'sandbox', 'reference' => ($provider === 'stripe' ? 'pi_' : 'CAP_').str_replace('-', '', $purchase->id),
        'amount_minor' => (int) $purchase->total_minor, 'currency' => 'USD', 'occurred_at' => now('UTC')->toIso8601ZuluString()];

    return app(RecurringSubscriptions::class)->confirmPayment($user, $purchase->id, $receipt);
}

function financeFixture(object $purchase, string $provider): object
{
    Http::swap(new Factory);
    Http::preventStrayRequests();
    $receipt = json_decode($purchase->receipt, true);
    $state = (object) ['receipt' => $receipt, 'refunds' => [], 'disputes' => [], 'refundCalls' => 0, 'fee' => 59,
        'amount' => $receipt['amount_minor'], 'timeout' => false, 'timeoutAfterRefund' => false, 'refundPending' => false];
    Http::fake([($provider === 'stripe' ? 'api.stripe.com/*' : 'api-m.sandbox.paypal.com/*') => function (OutboundRequest $request) use ($state, $purchase, $provider) {
        $path = parse_url($request->url(), PHP_URL_PATH);
        $reference = $state->receipt['reference'];
        $totalRefunded = array_sum(array_column(array_filter($state->refunds, fn ($row) => $row['status'] === 'succeeded'), 'amount_minor'));
        if ($provider === 'stripe') {
            if ($path === '/v1/payment_intents' && $request->method() === 'GET') {
                return Http::response(['has_more' => false, 'data' => [['id' => $reference, 'livemode' => false, 'status' => 'succeeded',
                    'amount_received' => $state->amount, 'currency' => 'usd', 'created' => strtotime($state->receipt['occurred_at']),
                    'metadata' => ['purchase_id' => $purchase->id, 'user_id' => $purchase->user_id]]]]);
            }
            if ($path === '/v1/payment_intents/'.$reference) {
                return Http::response(['id' => $reference, 'livemode' => false, 'status' => 'succeeded', 'currency' => 'usd', 'amount_received' => $state->amount,
                    'metadata' => ['purchase_id' => $purchase->id, 'user_id' => $purchase->user_id],
                    'latest_charge' => ['id' => 'ch_'.$reference, 'paid' => true, 'captured' => true, 'amount_refunded' => $totalRefunded,
                        'created' => strtotime($state->receipt['occurred_at']), 'balance_transaction' => ['fee' => $state->fee, 'currency' => 'usd']]]);
            }
            if ($path === '/v1/disputes') {
                return Http::response(['has_more' => false, 'data' => array_map(fn ($row) => ['id' => $row['reference'], 'status' => $row['status'],
                    'amount' => $row['amount_minor'], 'currency' => 'usd', 'is_charge_refundable' => false], $state->disputes)]);
            }
            if ($path === '/v1/refunds' && $request->method() === 'POST') {
                $state->refundCalls++;
                if ($state->timeout) {
                    return Http::failedConnection();
                }
                $state->refunds[] = ['reference' => 're_finance', 'amount_minor' => (int) $request['amount'], 'status' => $state->refundPending ? 'pending' : 'succeeded', 'request_id' => $request['metadata']['refund_request_id']];
                if ($state->timeoutAfterRefund) {
                    return Http::failedConnection();
                }

                return Http::response(['id' => 're_finance']);
            }
            $rows = array_map(fn ($row) => ['id' => $row['reference'], 'payment_intent' => $reference, 'status' => $row['status'], 'amount' => $row['amount_minor'], 'currency' => 'usd', 'metadata' => ['refund_request_id' => $row['request_id'] ?? null]], $state->refunds);
            if ($path === '/v1/refunds') {
                return Http::response(['has_more' => false, 'data' => $rows]);
            }
            if (str_starts_with($path, '/v1/refunds/')) {
                return Http::response(collect($rows)->firstWhere('id', basename($path)));
            }
        } else {
            if ($path === '/v1/oauth2/token') {
                return Http::response(['access_token' => 'fixture']);
            }
            $money = fn (int $amount) => ['value' => CreditPackages::money($amount), 'currency_code' => 'USD'];
            $capture = ['id' => $reference, 'status' => $totalRefunded >= $state->amount ? 'REFUNDED' : ($totalRefunded ? 'PARTIALLY_REFUNDED' : 'COMPLETED'),
                'amount' => $money($state->amount), 'create_time' => $state->receipt['occurred_at'],
                'supplementary_data' => ['related_ids' => ['order_id' => 'ORDER']], 'seller_receivable_breakdown' => ['paypal_fee' => $money($state->fee)]];
            if ($path === '/v2/payments/captures/'.$reference) {
                return Http::response($capture);
            }
            if ($path === '/v2/payments/captures/'.$reference.'/refund') {
                $state->refundCalls++;
                $state->refunds[] = ['reference' => 'REFUND', 'amount_minor' => (int) str_replace('.', '', $request['amount']['value']), 'status' => $state->refundPending ? 'pending' : 'succeeded'];

                return Http::response(['id' => 'REFUND']);
            }
            $rows = array_map(fn ($row) => ['id' => $row['reference'], 'status' => $row['status'] === 'succeeded' ? 'COMPLETED' : strtoupper($row['status']),
                'amount' => $money($row['amount_minor']), 'links' => [['rel' => 'up', 'href' => 'https://api-m.sandbox.paypal.com/v2/payments/captures/'.$reference]]], $state->refunds);
            if ($path === '/v2/checkout/orders/ORDER') {
                return Http::response(['id' => 'ORDER', 'purchase_units' => [['custom_id' => $purchase->id, 'payee' => ['merchant_id' => 'MERCHANT'],
                    'payments' => ['captures' => [$capture], 'refunds' => $rows]]]]);
            }
            if (str_starts_with($path, '/v2/payments/refunds/')) {
                return Http::response(collect($rows)->firstWhere('id', basename($path)));
            }
            if ($path === '/v1/customer/disputes') {
                return Http::response(['items' => array_map(fn ($row) => ['dispute_id' => $row['reference']], $state->disputes)]);
            }
            if (str_starts_with($path, '/v1/customer/disputes/')) {
                $row = collect($state->disputes)->firstWhere('reference', basename($path));

                return Http::response(['dispute_id' => $row['reference'], 'status' => $row['status'] === 'active' ? 'OPEN' : 'RESOLVED',
                    'dispute_outcome' => ['outcome_code' => $row['status'] === 'won' ? 'RESOLVED_SELLER_FAVOUR' : 'RESOLVED_BUYER_FAVOUR'],
                    'disputed_transactions' => [['seller_transaction_id' => $reference]], 'dispute_amount' => $money($row['amount_minor'])]);
            }
        }
        throw new RuntimeException('Unexpected finance fixture request '.$request->method().' '.$request->url());
    }]);

    return $state;
}
