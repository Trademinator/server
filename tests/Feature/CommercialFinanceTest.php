<?php

use App\Domain\Commercial\Billing\Invoices;
use App\Domain\Commercial\Billing\Reconciliation;
use App\Domain\Commercial\Billing\Refunds;
use App\Domain\Commercial\Billing\Taxes;
use App\Domain\Commercial\BillingCurrencies;
use App\Domain\Commercial\CommercialMonitor;
use App\Domain\Commercial\CreditLedger;
use App\Domain\Commercial\CreditPackages;
use App\Domain\Commercial\DocumentAcceptance;
use App\Domain\Commercial\Emergency;
use App\Domain\Commercial\Payments\PaymentProcessing;
use App\Domain\Commercial\RecurringSubscriptions;
use App\Jobs\ReconcileCommercialFinance;
use App\Models\User;
use App\Notifications\CommercialInvoice;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as OutboundRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/FinanceFixtures.php';

it('freezes effective dated taxes and identities without changing purchased credits', function (): void {
    $this->travelTo('2027-01-01 12:00 UTC');
    Notification::fake();
    $user = financeUser();
    $taxes = app(Taxes::class);
    $taxes->saveProfile($user, ['name' => 'Daniel', 'country' => 'CA', 'province' => 'ON', 'postal_code' => 'K6H', 'address' => 'Cornwall']);
    $taxes->addRule(['name' => 'HST', 'country' => 'CA', 'province' => 'ON', 'rate_ppm' => 130000, 'effective_at' => '2027-01-01 12:01:00'], $user->getKey());
    expect($taxes->quote($user, 1000, 'USD')['total_minor'])->toBe(1000);
    $this->travelTo('2027-01-01 12:01 UTC');
    $purchase = financePurchase($user);
    expect((int) $purchase->total_minor)->toBe(1130);
    expect(app(CreditLedger::class)->balance($user))->toBe(750);
    $document = DB::table('commercial_documents')->first();
    expect((int) $document->tax_minor)->toBe(130);
    $taxes->saveProfile($user, ['name' => 'Changed', 'country' => 'US', 'province' => 'NY', 'postal_code' => '10001', 'address' => 'New York']);
    expect(DB::table('commercial_documents')->first()->snapshot)->toBe($document->snapshot);
    expect(json_decode($document->snapshot, true)['buyer']['name'])->toBe('Daniel');
});

it('deduplicates invoices and separates yearly invoice credit note and sandbox sequences', function (): void {
    $this->travelTo('2027-01-01 12:00 UTC');
    Notification::fake();
    $user = financeUser();
    $purchase = financePurchase($user);
    $invoices = app(Invoices::class);
    $invoice = $invoices->issue($purchase);
    expect($invoices->issue($purchase)->id)->toBe($invoice->id);
    $note = $invoices->reverse($purchase, 1000, 'Refund');
    expect($invoice->number)->toBe('TEST-INV-2027-000001');
    expect($note->number)->toBe('TEST-CN-2027-000001');
    expect($invoices->reverse($purchase, 1000, 'Refund'))->toBeNull();
    $this->travelTo('2028-01-01 12:00 UTC');
    expect($invoices->issue(financePurchase($user))->number)->toBe('TEST-INV-2028-000001');
    $this->assertDatabaseCount('commercial_documents', 3);
});

it('reconciles provider refunds once and records consumed credits as loss without customer debt', function (string $provider): void {
    $this->freezeTime();
    Queue::fake([ReconcileCommercialFinance::class]);
    Notification::fake();
    $user = financeUser($provider);
    $purchase = financePurchase($user, $provider);
    $state = financeFixture($purchase, $provider);
    $ledger = app(CreditLedger::class);
    $ledger->debit($user, 'consume', 600, 'Paid market hours');
    $state->refunds = [['reference' => 'refund1', 'amount_minor' => 500, 'status' => 'succeeded']];
    $reconciliation = app(Reconciliation::class);
    $reconciliation->purchase($purchase->id);
    $reconciliation->purchase($purchase->id);
    expect($ledger->balance($user))->toBe(0);
    expect((int) DB::table('commercial_credit_lot_balances')->value('loss'))->toBe(225);
    expect((int) DB::table('commercial_credit_lot_balances')->value('revoked'))->toBe(375);
    $this->assertDatabaseCount('commercial_money_observations', 1);
    $state->refunds[] = ['reference' => 'refund2', 'amount_minor' => 500, 'status' => 'succeeded'];
    $reconciliation->purchase($purchase->id);
    expect((int) DB::table('commercial_credit_lot_balances')->value('loss'))->toBe(600);
    expect((int) DB::table('commercial_documents')->where('kind', 'credit_note')->sum('total_minor'))->toBe(1000);
    expect((int) DB::table('commercial_money_states')->value('fee_minor'))->toBe(59);
    expect($state->refundCalls)->toBe(0);
})->with(['stripe', 'paypal']);

it('freezes all service and billing during disputes and restores only the dispute hold when the seller wins', function (string $provider): void {
    $this->freezeTime();
    Queue::fake([ReconcileCommercialFinance::class]);
    Notification::fake();
    $user = financeUser($provider);
    $purchase = financePurchase($user, $provider);
    $state = financeFixture($purchase, $provider);
    $state->disputes = [['reference' => 'dispute1', 'status' => 'active', 'amount_minor' => 1000]];
    app(Reconciliation::class)->purchase($purchase->id);
    expect($user->fresh()->suspended_at)->not->toBeNull();
    expect(fn () => app(CreditLedger::class)->debit($user, 'blocked', 1, 'Blocked'))->toThrow(InvalidArgumentException::class);
    $this->actingAs($user->fresh())->get('/dashboard')->assertForbidden();
    $state->disputes[0]['status'] = 'won';
    app(Reconciliation::class)->purchase($purchase->id);
    expect($user->fresh()->suspended_at)->toBeNull();
    expect(app(CreditLedger::class)->balance($user))->toBe(750);
})->with(['stripe', 'paypal']);

it('permanently closes a customer win and does not resurrect the account on a later seller win', function (string $provider): void {
    $this->freezeTime();
    Queue::fake([ReconcileCommercialFinance::class]);
    Notification::fake();
    $user = financeUser($provider);
    $purchase = financePurchase($user, $provider);
    $state = financeFixture($purchase, $provider);
    $state->disputes = [['reference' => 'dispute1', 'status' => 'lost', 'amount_minor' => 1000]];
    app(Reconciliation::class)->purchase($purchase->id);
    expect($user->fresh()->commercial_closed_at)->not->toBeNull();
    expect(app(CreditLedger::class)->balance($user))->toBe(0);
    Queue::assertPushed(ReconcileCommercialFinance::class, fn ($job) => $job->id === $purchase->id);
    $state->disputes[0]['status'] = 'won';
    app(Reconciliation::class)->purchase($purchase->id);
    expect($user->fresh()->commercial_closed_at)->not->toBeNull();
    expect($user->fresh()->suspended_at)->not->toBeNull();
    $this->assertDatabaseHas('commercial_finance_reviews', ['reason' => 'provider_reversal_decreased']);
})->with(['stripe', 'paypal']);

it('submits an approved refund once and recovers its credit note through reconciliation', function (string $provider): void {
    $this->freezeTime();
    Queue::fake([ReconcileCommercialFinance::class]);
    Notification::fake();
    $user = financeUser($provider);
    $purchase = financePurchase($user, $provider);
    $state = financeFixture($purchase, $provider);
    app(Reconciliation::class)->purchase($purchase->id);
    $refunds = app(Refunds::class);
    config(['operations.owner_uuid' => $user->getKey()]);
    $request = $refunds->request($purchase->id, 'confirmed_fraud', 'Verified payment fraud', $user->getKey(), 'refund-key');
    $refunds->process($request->id);
    $refunds->process($request->id);
    app(Reconciliation::class)->purchase($purchase->id);
    expect($state->refundCalls)->toBe(1);
    expect(app(CreditLedger::class)->balance($user))->toBe(0);
    $this->assertDatabaseHas('commercial_refund_requests', ['id' => $request->id, 'status' => 'completed']);
    $this->assertDatabaseCount('commercial_documents', 2);
})->with(['stripe', 'paypal']);

it('does not blindly resubmit a refund after the safe retry window expires', function (): void {
    $this->travelTo('2027-01-01 12:00 UTC');
    Queue::fake([ReconcileCommercialFinance::class]);
    Notification::fake();
    $user = financeUser();
    $purchase = financePurchase($user);
    $state = financeFixture($purchase, 'stripe');
    app(Reconciliation::class)->purchase($purchase->id);
    config(['operations.owner_uuid' => $user->getKey()]);
    $request = app(Refunds::class)->request($purchase->id, 'confirmed_fraud', 'Verified fraud', $user->getKey(), 'timeout');
    $state->timeout = true;
    expect(fn () => app(Refunds::class)->process($request->id))->toThrow(ConnectionException::class);
    $this->travelTo('2027-01-01 12:11 UTC');
    app(Refunds::class)->process($request->id);
    $this->assertDatabaseHas('commercial_refund_requests', ['id' => $request->id, 'status' => 'review']);
    expect($state->refundCalls)->toBe(1);
});

it('records provider money as authoritative and flags mismatches without issuing replacement credits', function (): void {
    $this->freezeTime();
    Notification::fake();
    $user = financeUser();
    $purchase = financePurchase($user);
    $state = financeFixture($purchase, 'stripe');
    $state->amount = 900;
    app(Reconciliation::class)->purchase($purchase->id);
    $this->assertDatabaseHas('commercial_money_states', ['amount_minor' => 900]);
    $this->assertDatabaseHas('commercial_finance_reviews', ['reason' => 'captured_amount_or_currency_mismatch']);
    expect(app(CreditLedger::class)->balance($user))->toBe(750);
    expect(DB::table('commercial_credit_purchases')->where('id', $purchase->id)->value('receipt'))->toBe($purchase->receipt);
});

it('protects billing documents from other users and produces downloadable and bulk PDFs', function (): void {
    Notification::fake();
    $user = financeUser();
    $purchase = financePurchase($user);
    $document = app(Invoices::class)->issue($purchase);
    $this->get(route('billing.download', $document->id))->assertRedirect(route('login'));
    $this->actingAs(User::factory()->create())->get(route('billing.download', $document->id))->assertNotFound();
    $this->post(route('billing.bulk'), ['documents' => [$document->id]])->assertNotFound();
    $this->actingAs($user)->get(route('billing.download', $document->id))->assertOk()->assertHeader('Content-Type', 'application/pdf');
    $this->post(route('billing.bulk'), ['documents' => [$document->id]])->assertOk()->assertSee('%PDF-', false);
    $this->get(route('billing.index'))->assertOk()->assertSee($document->number);
    $mail = (new CommercialInvoice($document->id))->toMail($user);
    expect($mail->rawAttachments[0]['data'])->toStartWith('%PDF-1.4');
});

it('keeps owner finance administration protected and excludes sandbox documents from the default sales view', function (): void {
    Notification::fake();
    $owner = financeUser();
    financePurchase($owner);
    $this->get(route('owner.commercial.billing.index'))->assertRedirect(route('login'));
    $this->actingAs($owner)->get(route('owner.commercial.billing.index'))->assertForbidden();
    config(['operations.owner_uuid' => $owner->getKey()]);
    $this->get(route('owner.commercial.billing.index'))->assertRedirect(route('password.confirm'));
    $this->withSession(['auth.password_confirmed_at' => time()])->get(route('owner.commercial.billing.index'))->assertOk()->assertDontSee('TEST-INV-');
    $this->get(route('owner.commercial.billing.index', ['environment' => 'sandbox']))->assertOk()->assertSee('TEST-INV-');
    $this->get(route('owner.commercial.credits'))->assertOk()->assertDontSee('Net sales before fees');
    $this->get(route('owner.commercial.credits', ['environment' => 'sandbox']))->assertOk()->assertSee('Net sales before fees')->assertSee('USD');
});

it('requires tax confirmation and live readiness before preparing a provider payment', function (): void {
    $user = financeUser();
    $taxes = app(Taxes::class);
    $taxes->saveProfile($user, ['name' => 'Daniel', 'country' => 'CA', 'province' => 'ON', 'postal_code' => 'K6H', 'address' => 'Cornwall']);
    $price = app(CreditPackages::class)->current('starter');
    $input = ['request_id' => (string) Str::uuid7(), 'kind' => 'one_time', 'package' => 'starter', 'price_id' => $price->id,
        'amount_minor' => 1000, 'currency' => 'USD', 'provider' => 'stripe', 'environment' => 'sandbox'];
    expect(fn () => app(PaymentProcessing::class)->prepare($user, $input, []))->toThrow(InvalidArgumentException::class, 'tax changed');
    $quote = $taxes->quote($user, 1000, 'USD');
    $checkout = app(PaymentProcessing::class)->prepare($user, [...$input, 'tax_quote_hash' => $quote['hash']], []);
    expect((int) $checkout->amount_minor)->toBe(1000);
    expect(fn () => $taxes->requireReady($user, 'live'))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
});

it('queues incremental and comprehensive reconciliation without charging providers', function (): void {
    Notification::fake();
    Queue::fake([ReconcileCommercialFinance::class]);
    $user = financeUser();
    $purchase = financePurchase($user);
    $this->artisan('trademinator:commercial-finance')->assertSuccessful();
    $this->artisan('trademinator:commercial-finance --full')->assertSuccessful();
    Queue::assertPushed(ReconcileCommercialFinance::class, fn ($job) => $job->id === $purchase->id && $job->queue === 'commercial');
    Http::assertNothingSent();
});

it('closes a buyer-won account without refunding any other payment', function (): void {
    $this->freezeTime();
    Queue::fake([ReconcileCommercialFinance::class]);
    Notification::fake();
    $user = financeUser();
    $disputed = financePurchase($user);
    $other = financePurchase($user);
    $state = financeFixture($disputed, 'stripe');
    $state->disputes = [['reference' => 'dispute1', 'status' => 'lost', 'amount_minor' => 1000]];
    app(Reconciliation::class)->purchase($disputed->id);
    $otherState = financeFixture($other, 'stripe');
    app(Reconciliation::class)->purchase($other->id);
    app(Reconciliation::class)->purchase($other->id);
    expect($otherState->refundCalls)->toBe(0);
    expect(app(CreditLedger::class)->balance($user))->toBe(750);
    $this->assertDatabaseCount('commercial_refund_requests', 0);
    expect($user->fresh()->commercial_closed_at)->not->toBeNull();
});

it('retains an independent owner suspension when the provider resolves the dispute for the seller', function (): void {
    $this->freezeTime();
    Notification::fake();
    $user = financeUser();
    $purchase = financePurchase($user);
    $user->forceFill(['suspended_at' => now()->subDay()])->save();
    $state = financeFixture($purchase, 'stripe');
    $state->disputes = [['reference' => 'dispute1', 'status' => 'active', 'amount_minor' => 1000]];
    app(Reconciliation::class)->purchase($purchase->id);
    $state->disputes[0]['status'] = 'won';
    app(Reconciliation::class)->purchase($purchase->id);
    expect($user->fresh()->suspended_at->equalTo(now()->subDay()->startOfSecond()))->toBeTrue();
});

it('recovers missing provider references and issuance from a paginated read-only provider scan', function (): void {
    $this->travelTo('2027-01-02 12:00 UTC');
    Queue::fake([ReconcileCommercialFinance::class]);
    Notification::fake();
    $user = financeUser();
    $purchase = app(RecurringSubscriptions::class)->oneTime($user, 'starter', 'USD');
    $receipt = ['provider' => 'stripe', 'environment' => 'sandbox', 'reference' => 'pi_discovered', 'amount_minor' => 1000,
        'currency' => 'USD', 'occurred_at' => now('UTC')->toIso8601ZuluString()];
    $fixturePurchase = (object) [...(array) $purchase, 'receipt' => json_encode($receipt)];
    financeFixture($fixturePurchase, 'stripe');
    $reconciliation = app(Reconciliation::class);
    $reconciliation->dispatch(true);
    $scan = DB::table('commercial_finance_scans')->first();
    $reconciliation->scan($scan->id);
    $reconciliation->purchase($purchase->id);
    $reconciliation->purchase($purchase->id);
    expect(app(CreditLedger::class)->balance($user))->toBe(750);
    $this->assertDatabaseCount('commercial_documents', 1);
    $this->assertDatabaseHas('commercial_finance_scans', ['id' => $scan->id, 'status' => 'completed']);
    Http::assertNotSent(fn (OutboundRequest $request) => $request->method() === 'POST');
});

it('creates a credit note and replacement for an invoice identity correction without altering the original', function (): void {
    Notification::fake();
    $user = financeUser();
    $purchase = financePurchase($user);
    $invoices = app(Invoices::class);
    $original = $invoices->issue($purchase);
    $replacement = $invoices->correct($original->id, ['name' => 'Corrected name'], 'Correct billing name', $user->getKey());
    expect($replacement->original_id)->toBe($original->id);
    expect(DB::table('commercial_documents')->where('id', $original->id)->value('snapshot'))->toBe($original->snapshot);
    $invoices->reverse($purchase, 1000, 'Refund after correction');
    expect((int) DB::table('commercial_documents')->where('kind', 'invoice')->sum('total_minor')
        - (int) DB::table('commercial_documents')->where('kind', 'credit_note')->sum('total_minor'))->toBe(0);
    expect(app(CreditLedger::class)->balance($user))->toBe(750);
});

it('does not revoke credits for a pending refund and does not allow a concurrent second refund request', function (): void {
    $this->freezeTime();
    Notification::fake();
    Queue::fake([ReconcileCommercialFinance::class]);
    $user = financeUser();
    $purchase = financePurchase($user);
    $state = financeFixture($purchase, 'stripe');
    app(Reconciliation::class)->purchase($purchase->id);
    config(['operations.owner_uuid' => $user->getKey()]);
    $request = app(Refunds::class)->request($purchase->id, 'confirmed_fraud', 'Verified payment fraud', $user->getKey(), 'first');
    expect(app(Refunds::class)->request($purchase->id, 'confirmed_fraud', 'Verified payment fraud', $user->getKey(), 'second'))->toBeNull();
    $state->refundPending = true;
    app(Refunds::class)->process($request->id);
    app(Reconciliation::class)->purchase($purchase->id);
    expect(app(CreditLedger::class)->balance($user))->toBe(750);
    $this->assertDatabaseCount('commercial_documents', 1);
});

it('recovers a refund whose successful provider response was lost without resubmitting money', function (): void {
    $this->freezeTime();
    Queue::fake([ReconcileCommercialFinance::class]);
    Notification::fake();
    $user = financeUser();
    $purchase = financePurchase($user);
    $state = financeFixture($purchase, 'stripe');
    $reconciliation = app(Reconciliation::class);
    $reconciliation->purchase($purchase->id);
    config(['operations.owner_uuid' => $user->getKey()]);
    $request = app(Refunds::class)->request($purchase->id, 'confirmed_fraud', 'Verified payment fraud', $user->getKey(), 'lost-response');
    $state->timeoutAfterRefund = true;
    expect(fn () => app(Refunds::class)->process($request->id))->toThrow(ConnectionException::class);
    $this->assertDatabaseHas('commercial_refund_requests', ['id' => $request->id, 'remote_id' => null]);
    $reconciliation->purchase($purchase->id);
    app(Refunds::class)->process($request->id);
    $this->assertDatabaseHas('commercial_refund_requests', ['id' => $request->id, 'status' => 'completed', 'remote_id' => 're_finance']);
    expect($state->refundCalls)->toBe(1);
    expect(app(CreditLedger::class)->balance($user))->toBe(0);
});

it('uses authenticated dispute webhooks immediately and fresh provider evidence despite replayed event order', function (): void {
    $this->freezeTime();
    Queue::fake([ReconcileCommercialFinance::class]);
    Notification::fake();
    $user = financeUser();
    $purchase = financePurchase($user);
    $state = financeFixture($purchase, 'stripe');
    $state->disputes = [['reference' => 'dispute1', 'status' => 'active', 'amount_minor' => 1000]];
    $body = json_encode(['id' => 'evt_dispute', 'livemode' => false, 'type' => 'charge.dispute.created',
        'data' => ['object' => ['id' => 'dispute1', 'payment_intent' => $state->receipt['reference']]]]);
    $signature = hash_hmac('sha256', now()->timestamp.'.'.$body, 'whsec_finance');
    $headers = ['CONTENT_TYPE' => 'application/json', 'HTTP_STRIPE_SIGNATURE' => 't='.now()->timestamp.',v1='.$signature];
    $this->call('POST', '/api/payments/webhooks/stripe/sandbox', [], [], [], $headers, $body)->assertOk();
    expect($user->fresh()->suspended_at)->not->toBeNull();
    expect(array_column(Emergency::rules($user->getKey()), 'action'))->toContain('CANCEL_MANAGED_ORDERS', 'SUSPEND_TRADING', 'FREEZE_CREDITS');
    $state->disputes[0]['status'] = 'lost';
    $this->call('POST', '/api/payments/webhooks/stripe/sandbox', [], [], [], $headers, $body)->assertOk();
    $this->call('POST', '/api/payments/webhooks/stripe/sandbox', [], [], [], $headers, $body)->assertOk();
    expect($user->fresh()->commercial_closed_at)->not->toBeNull();
    $this->assertDatabaseCount('commercial_payment_webhooks', 1);
    $this->assertDatabaseCount('commercial_credit_entries', 2);
});

it('keeps a permanently closed account blocked even if an owner attempts restoration', function (): void {
    $owner = financeUser();
    $customer = User::factory()->create(['suspended_at' => now(), 'commercial_closed_at' => now()]);
    config(['operations.owner_uuid' => $owner->getKey()]);
    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])->put(route('owner.users.update', $customer), ['operation' => 'restore', 'reason' => 'Test review'])->assertUnprocessable();
    expect($customer->fresh()->suspended_at)->not->toBeNull();
});

it('requires verified exemption evidence and invalidates it when the customer changes their address', function (): void {
    $this->travelTo('2027-01-01 12:00 UTC');
    $user = financeUser();
    $taxes = app(Taxes::class);
    $profile = ['name' => 'Company', 'country' => 'CA', 'province' => 'ON', 'postal_code' => 'K6H', 'address' => 'Cornwall', 'tax_id' => 'Business ID'];
    $taxes->saveProfile($user, $profile);
    $taxes->addRule(['name' => 'HST', 'country' => 'CA', 'province' => 'ON', 'rate_ppm' => 130000, 'effective_at' => '2027-01-01 12:01 UTC'], $user->getKey());
    app(BillingCurrencies::class)->recordVerifiedCountry($user, 'CA', 'owner_review', 'verified');
    $this->travelTo('2027-01-01 12:02 UTC');
    expect($taxes->quote($user, 1000, 'USD')['tax_minor'])->toBe(130);
    $taxes->exemption($user, '2027-02-01 UTC', 'Verified exemption certificate', $user->getKey());
    expect($taxes->quote($user, 1000, 'USD')['tax_minor'])->toBe(0);
    $taxes->saveProfile($user, [...$profile, 'name' => 'Changed company', 'exemption' => true]);
    expect($taxes->quote($user, 1000, 'USD')['tax_minor'])->toBe(130);
});

it('preserves grants and unrelated purchase credits when a source payment is refunded', function (): void {
    $this->freezeTime();
    Notification::fake();
    $user = financeUser();
    $purchase = financePurchase($user);
    $ledger = app(CreditLedger::class);
    $ledger->issue($user, 'grant', 50, ['origin' => 'owner_grant', 'reference' => 'grant'], 'Owner grant', $user->getKey());
    $state = financeFixture($purchase, 'stripe');
    $state->refunds = [['reference' => 'refund1', 'amount_minor' => 1000, 'status' => 'succeeded']];
    app(Reconciliation::class)->purchase($purchase->id);
    expect($ledger->balance($user))->toBe(50);
    $this->assertDatabaseCount('commercial_documents', 2);
});

it('rejects a provider billing country that differs from the immutable tax snapshot', function (): void {
    $user = financeUser();
    $taxes = app(Taxes::class);
    $taxes->saveProfile($user, ['name' => 'Daniel', 'country' => 'CA', 'province' => 'ON', 'postal_code' => 'K6H', 'address' => 'Cornwall']);
    $purchase = app(RecurringSubscriptions::class)->oneTime($user, 'starter', 'USD');
    expect(fn () => $taxes->verifyCountry($purchase, 'US', 'sandbox'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $taxes->verifyCountry($purchase, '', 'live'))->toThrow(InvalidArgumentException::class);
    $taxes->verifyCountry($purchase, 'CA', 'live');
    expect(app(CreditLedger::class)->balance($user))->toBe(0);
});

it('rechecks provider money automatically and escalates only persistent differences', function (bool $recover) {
    $this->freezeTime();
    Notification::fake();
    $user = financeUser();
    $purchase = financePurchase($user);
    $state = financeFixture($purchase, 'stripe');
    $actual = $state->amount;
    $state->amount = 900;
    app(Reconciliation::class)->purchase($purchase->id);
    $monitor = app(CommercialMonitor::class);
    $monitor->run($user, 'payments');
    $monitor->run($user, 'payments');
    $rows = DB::table('commercial_diagnostics')->where('category', 'payments');
    expect($rows->max('attempts'))->toBe(1)->and($rows->pluck('status')->unique()->all())->toBe(['retrying']);
    if ($recover) {
        $state->amount = $actual;
    }
    foreach ([1, 2, 3] as $_) {
        $this->travel(15)->minutes();
        $monitor->run($user, 'payments');
    }
    expect($rows->pluck('status')->unique()->all())->toBe([$recover ? 'resolved' : 'review'])
        ->and(DB::table('commercial_finance_reviews')->whereNull('resolved_at')->count())->toBe($recover ? 0 : 1)
        ->and(app(CreditLedger::class)->balance($user))->toBe(750);
    Http::assertNotSent(fn ($r) => $r->method() !== 'GET');
})->with([true, false]);

it('restores only missing dispute controls after fresh provider confirmation', function () {
    Notification::fake();
    $user = financeUser();
    $purchase = financePurchase($user);
    $state = financeFixture($purchase, 'stripe');
    $state->disputes = [['reference' => 'hold1', 'status' => 'active', 'amount_minor' => 1000]];
    app(Reconciliation::class)->purchase($purchase->id);
    DB::table('emergency_controls')->where('action', 'CANCEL_MANAGED_ORDERS')->update(['released_at' => now()]);
    foreach ([1, 2] as $_) {
        app(CommercialMonitor::class)->run($user->fresh(), 'payments');
    }
    expect(Emergency::missingDisputeControls($user->getKey()))->toBe([])
        ->and(DB::table('emergency_controls')->where('source', 'dispute')->whereNull('released_at')->count())->toBe(5);
});

it('restores a missing future renewal date from the verified paid cycle', function () {
    $this->freezeTime();
    Notification::fake();
    $user = financeUser();
    $service = app(RecurringSubscriptions::class);
    $purchase = $service->start($user, 'starter', 'USD');
    $receipt = ['provider' => 'stripe', 'environment' => 'sandbox', 'reference' => 'pi_'.str_replace('-', '', $purchase->id),
        'amount_minor' => (int) $purchase->total_minor, 'currency' => 'USD', 'occurred_at' => now('UTC')->toIso8601ZuluString()];
    $purchase = $service->confirmPayment($user, $purchase->id, $receipt);
    financeFixture($purchase, 'stripe');
    app(Reconciliation::class)->purchase($purchase->id);
    $date = $service->current($user)->next_renewal_at;
    DB::table('commercial_recurring_subscriptions')->update(['next_renewal_at' => null]);
    app(CommercialMonitor::class)->run($user, 'payments');
    expect($service->current($user)->next_renewal_at)->toBe($date)->and(DB::table('commercial_credit_entries')->count())->toBe(1);
    Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
});

it('limits the checkout disclosure to confirmed payment fraud and explains free evaluation', function (): void {
    $purchase = DocumentAcceptance::DOCUMENTS['purchase'];
    expect($purchase)->toContain('one paper market for free', 'Only confirmed payment fraud', 'Mandatory legal rights')
        ->not->toContain('duplicate billing', 'seven days');
});

it('requires explicit owner confirmation and evidence before submitting a fraud refund', function (): void {
    Queue::fake([ReconcileCommercialFinance::class]);
    Notification::fake();
    $user = financeUser();
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->getKey()]);
    $purchase = financePurchase($user);
    $state = financeFixture($purchase, 'stripe');
    $url = route('owner.commercial.billing.refund');
    $input = ['purchase_id' => $purchase->id, 'request_id' => (string) Str::uuid7(),
        'reason' => 'confirmed_fraud', 'details' => 'Provider case 123', 'confirm' => '1'];
    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()]);
    $this->post($url, $input)->assertSessionHasErrors('fraud_confirmed');
    $input['fraud_confirmed'] = '1';
    $this->post($url, [...$input, 'details' => '  '])->assertSessionHasErrors('details');
    foreach (['duplicate', 'dispute_loss', 'fraudulent', 'first_purchase'] as $reason) {
        $this->post($url, [...$input, 'reason' => $reason])->assertSessionHasErrors('reason');
        expect(fn () => app(Refunds::class)->request($purchase->id, $reason, 'Case', $owner->getKey(), 'invalid'))
            ->toThrow(InvalidArgumentException::class);
    }
    expect(fn () => app(Refunds::class)->request($purchase->id, 'confirmed_fraud', 'Case', $user->getKey(), 'nonowner'))
        ->toThrow(InvalidArgumentException::class);
    $this->assertDatabaseCount('commercial_refund_requests', 0);
    $this->post($url, $input)->assertSessionHasNoErrors();
    $this->assertDatabaseHas('commercial_refund_requests', ['actor_id' => $owner->getKey(), 'reason' => 'confirmed_fraud',
        'purchase_id' => $purchase->id, 'details' => 'Provider case 123', 'status' => 'prepared']);
    expect($state->refundCalls)->toBe(0);
});

it('holds legacy queued refunds without making a provider payment', function (string $reason): void {
    Queue::fake([ReconcileCommercialFinance::class]);
    Notification::fake();
    $user = financeUser();
    config(['operations.owner_uuid' => $user->getKey()]);
    $purchase = financePurchase($user);
    $state = financeFixture($purchase, 'stripe');
    app(Reconciliation::class)->purchase($purchase->id);
    $id = (string) Str::uuid7();
    DB::table('commercial_refund_requests')->insert(['id' => $id, 'purchase_id' => $purchase->id,
        'operation_key' => 'legacy', 'actor_id' => $user->getKey(), 'reason' => $reason,
        'amount_minor' => 1000, 'details' => 'Old policy', 'status' => 'prepared']);
    app(Refunds::class)->process($id);
    $this->assertDatabaseHas('commercial_refund_requests', ['id' => $id, 'status' => 'review']);
    expect($state->refundCalls)->toBe(0);
})->with(['duplicate', 'dispute_loss', 'fraudulent']);

it('tracks a legacy refund already accepted by the provider without resubmitting it', function (): void {
    Queue::fake([ReconcileCommercialFinance::class]);
    Notification::fake();
    $user = financeUser();
    $purchase = financePurchase($user);
    $state = financeFixture($purchase, 'stripe');
    app(Reconciliation::class)->purchase($purchase->id);
    $id = (string) Str::uuid7();
    DB::table('commercial_refund_requests')->insert(['id' => $id, 'purchase_id' => $purchase->id,
        'operation_key' => 'submitted', 'remote_id' => 're_previous', 'reason' => 'duplicate',
        'amount_minor' => 1000, 'details' => 'Old policy', 'status' => 'pending']);
    $state->refunds[] = ['reference' => 're_previous', 'amount_minor' => 1000, 'status' => 'succeeded'];
    app(Refunds::class)->process($id);
    $this->assertDatabaseHas('commercial_refund_requests', ['id' => $id, 'status' => 'completed']);
    app(Reconciliation::class)->purchase($purchase->id);
    expect($state->refundCalls)->toBe(0);
    expect(app(CreditLedger::class)->balance($user))->toBe(0);
});
