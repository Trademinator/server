<?php

use App\Domain\Commercial\BillingCurrencies;
use App\Domain\Commercial\CommercialSettings;
use App\Domain\Commercial\CreditLedger;
use App\Domain\Commercial\CreditPackages;
use App\Domain\Commercial\RecurringSubscriptions;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

function creditReceipt(object $purchase, string $reference, string $environment = 'sandbox'): array
{
    return ['provider' => 'stripe', 'environment' => $environment, 'reference' => $reference,
        'amount_minor' => (int) $purchase->amount_minor, 'currency' => $purchase->currency,
        'occurred_at' => CarbonImmutable::now('UTC')->toIso8601ZuluString()];
}

function creditSubscriber(string $slug = 'starter'): User
{
    DB::table('commercial_credit_packages')->update(['purchasable' => true]);
    $user = User::factory()->create();
    $service = app(RecurringSubscriptions::class);
    $purchase = $service->start($user, $slug, 'USD');
    $service->confirmPayment($user, $purchase->id, creditReceipt($purchase, 'initial-'.$user->getKey()));

    return $user;
}

function changeCreditPrice(User $actor, string $slug, string $amount, bool $grandfather = true): void
{
    app(CreditPackages::class)->update($slug, $actor->getKey(), ['revision' => app(CommercialSettings::class)->current()->revision,
        'prices' => ['USD' => ['one_time' => '25.00', 'recurring' => $amount]], 'purchasable' => true, 'grandfather_existing' => $grandfather]);
}

it('requires verified payment before issuing credits and enforces one recurring agreement', function (): void {
    $this->travelTo('2027-01-31 12:34:56 UTC');
    DB::table('commercial_credit_packages')->update(['purchasable' => true]);
    $user = User::factory()->create();
    $service = app(RecurringSubscriptions::class);
    $purchase = $service->start($user, 'starter', 'USD');
    expect(app(CreditLedger::class)->balance($user))->toBe(0);
    expect($service->current($user)->status)->toBe('pending');
    expect(fn () => $service->start($user, 'basic', 'USD'))->toThrow(InvalidArgumentException::class);
    $receipt = creditReceipt($purchase, 'first');

    $service->confirmPayment($user, $purchase->id, $receipt);
    $service->confirmPayment($user, $purchase->id, $receipt);

    expect(app(CreditLedger::class)->balance($user))->toBe(750);
    $this->assertDatabaseCount('commercial_credit_entries', 1);
    $this->assertDatabaseHas('commercial_recurring_subscriptions', ['user_id' => $user->getKey(), 'status' => 'active',
        'next_renewal_at' => '2027-02-28 12:34:56', 'anniversary_day' => 31, 'amount_minor' => 920]);
    expect(fn () => $service->start($user, 'basic', 'USD'))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
});

it('keeps the original monthly anniversary through short months and late confirmations', function (string $start, string $february, string $march): void {
    $this->travelTo($start);
    $user = creditSubscriber();
    $service = app(RecurringSubscriptions::class);
    expect($service->current($user)->next_renewal_at)->toBe($february);
    $this->travelTo(CarbonImmutable::parse($february, 'UTC')->addDays(3));
    $purchase = $service->renewal($user);
    expect($service->renewal($user)->id)->toBe($purchase->id);
    $service->confirmPayment($user, $purchase->id, creditReceipt($purchase, 'renewal'));

    expect($service->current($user)->next_renewal_at)->toBe($march);
    expect(app(CreditLedger::class)->balance($user))->toBe(1500);
})->with([
    ['2027-01-31 12:00:00 UTC', '2027-02-28 12:00:00', '2027-03-31 12:00:00'],
    ['2028-01-30 12:00:00 UTC', '2028-02-29 12:00:00', '2028-03-30 12:00:00'],
    ['2027-01-29 12:00:00 UTC', '2027-02-28 12:00:00', '2027-03-29 12:00:00'],
]);

it('applies upgrades and downgrades only at the next renewal with no proration', function (string $from, string $to, int $initial, int $next): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    $user = creditSubscriber($from);
    $service = app(RecurringSubscriptions::class);
    $old = $service->current($user)->price_id;
    $this->travelTo('2027-02-10 12:00 UTC');
    $service->schedule($user, $to);
    expect($service->current($user)->price_id)->toBe($old);
    expect(app(CreditLedger::class)->balance($user))->toBe($initial);
    expect(fn () => $service->renewal($user))->toThrow(InvalidArgumentException::class);
    $this->travelTo('2027-02-28 12:00 UTC');
    $purchase = $service->renewal($user);
    $service->confirmPayment($user, $purchase->id, creditReceipt($purchase, 'changed'));

    expect(app(CreditLedger::class)->balance($user))->toBe($initial + $next);
    expect($service->current($user)->price_id)->toBe(app(CreditPackages::class)->current($to)->id);
    expect($service->current($user)->next_renewal_at)->toBe('2027-03-31 12:00:00');
    expect($service->current($user)->scheduled_change)->toBeNull();
})->with([['starter', 'business', 750, 37500], ['enterprise', 'basic', 75000, 3750]]);

it('allows repeated one-time purchases at full price without changing recurring state', function (): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    $user = creditSubscriber();
    $service = app(RecurringSubscriptions::class);
    $before = $service->current($user);
    $first = $service->oneTime($user, 'starter', 'USD');
    $second = $service->oneTime($user, 'starter', 'USD');
    expect((int) $first->amount_minor)->toBe(1000);
    $service->confirmPayment($user, $first->id, creditReceipt($first, 'topup-a'));
    $service->confirmPayment($user, $second->id, creditReceipt($second, 'topup-b', 'live'));

    expect($service->current($user))->toEqual($before);
    expect(app(CreditLedger::class)->balance($user))->toBe(2250);
    $this->assertDatabaseHas('commercial_credit_lots', ['origin' => 'one_time_purchase', 'environment' => 'live', 'amount_minor' => 1000]);
});

it('pauses immediately and preserves the old price for exactly the configured window', function (int $seconds, int $expected): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    $user = creditSubscriber();
    $service = app(RecurringSubscriptions::class);
    $this->travelTo('2027-02-10 12:00 UTC');
    $service->pause($user);
    changeCreditPrice($user, 'starter', '20.00');
    $until = $service->current($user)->price_retained_until;
    $service->pause($user);
    expect($service->current($user)->price_retained_until)->toBe($until);
    expect($service->current($user)->next_renewal_at)->toBeNull();
    expect(fn () => $service->renewal($user))->toThrow(InvalidArgumentException::class);
    expect(app(CreditLedger::class)->balance($user))->toBe(750);
    $this->travelTo(CarbonImmutable::parse('2027-02-17 12:00 UTC')->addSeconds($seconds));
    $purchase = $service->resume($user);
    expect((int) $purchase->amount_minor)->toBe($expected);
    expect($service->resume($user)->id)->toBe($purchase->id);
    expect($service->current($user)->status)->toBe('paused');
    $service->confirmPayment($user, $purchase->id, creditReceipt($purchase, 'resume'));

    expect($service->current($user)->anniversary_day)->toBe(17);
    expect($service->current($user)->next_renewal_at)->toBe('2027-03-17 12:00:'.($seconds === 1 ? '01' : '00'));
    expect(app(CreditLedger::class)->balance($user))->toBe(1500);
})->with([[0, 920], [1, 2000]]);

it('resumes after months without collecting paused cycles and applies the recurring price again', function (): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    $user = creditSubscriber();
    $service = app(RecurringSubscriptions::class);
    $service->pause($user);
    $this->travelTo('2027-08-19 10:00 UTC');
    $purchase = $service->resume($user);
    $service->confirmPayment($user, $purchase->id, creditReceipt($purchase, 'resume'));
    $service->pause($user);
    $purchase = $service->resume($user);
    $service->confirmPayment($user, $purchase->id, creditReceipt($purchase, 'resume-again'));

    expect(app(CreditLedger::class)->balance($user))->toBe(2250);
    expect($service->current($user)->next_renewal_at)->toBe('2027-09-19 10:00:00');
    $this->assertDatabaseCount('commercial_credit_purchases', 3);
    expect((int) $purchase->amount_minor)->toBe(920);
});

it('honours grandfathering by default and applies an explicit owner override at renewal', function (bool $grandfather, int $expected): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    $user = creditSubscriber();
    changeCreditPrice($user, 'starter', '20.00', $grandfather);
    $this->travelTo('2027-02-28 12:00 UTC');
    $purchase = app(RecurringSubscriptions::class)->renewal($user);

    expect((int) $purchase->amount_minor)->toBe($expected);
})->with([[true, 920], [false, 2000]]);

it('loses grandfathering on cancellation or a scheduled package change even when paused', function (): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    $user = creditSubscriber();
    $service = app(RecurringSubscriptions::class);
    changeCreditPrice($user, 'starter', '20.00');
    $service->schedule($user, 'basic');
    $service->pause($user);
    expect($service->current($user)->price_retained_until)->toBeNull();
    $resume = $service->resume($user);
    expect((int) $resume->credits)->toBe(3750);
    $service->cancel($user);
    expect(fn () => $service->confirmPayment($user, $resume->id, creditReceipt($resume, 'late-resume')))->toThrow(InvalidArgumentException::class);
    expect(fn () => $service->resume($user))->toThrow(InvalidArgumentException::class);
    $purchase = $service->start($user, 'starter', 'USD');

    expect((int) $purchase->amount_minor)->toBe(2000);
    expect(app(CreditLedger::class)->balance($user))->toBe(750);
});

it('keeps credits on failed payments and suspends only recurring billing after the final failure', function (): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    $user = creditSubscriber();
    $service = app(RecurringSubscriptions::class);
    $this->travelTo('2027-02-28 12:00 UTC');
    $purchase = $service->renewal($user);
    $service->fail($user, $purchase->id);
    expect($service->current($user)->status)->toBe('active');
    $service->fail($user, $purchase->id, true);

    expect($service->current($user)->status)->toBe('suspended');
    expect($service->current($user)->price_retained_until)->toBeNull();
    expect(app(CreditLedger::class)->balance($user))->toBe(750);
    expect(fn () => $service->confirmPayment($user, $purchase->id, creditReceipt($purchase, 'late')))->toThrow(InvalidArgumentException::class);
    $this->assertDatabaseCount('commercial_credit_entries', 1);
});

it('requires verified country and exact new-price confirmation for a currency change', function (): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    $user = creditSubscriber();
    $service = app(RecurringSubscriptions::class);
    app(CreditPackages::class)->update('starter', $user->getKey(), ['revision' => app(CommercialSettings::class)->current()->revision,
        'prices' => ['USD' => ['one_time' => '10.00', 'recurring' => '9.20'], 'CAD' => ['one_time' => '17.00', 'recurring' => '15.25']], 'purchasable' => true]);
    $price = app(CreditPackages::class)->current('starter');
    expect(fn () => $service->changeCurrency($user, 'CAD', $price->id, 1525))->toThrow(InvalidArgumentException::class);
    app(BillingCurrencies::class)->recordVerifiedCountry($user, 'CA', 'stripe', 'billing-proof');
    expect(fn () => $service->changeCurrency($user, 'CAD', $price->id, 1524))->toThrow(InvalidArgumentException::class);
    $service->changeCurrency($user, 'CAD', $price->id, 1525);
    expect($service->current($user)->currency)->toBe('USD');
    $this->travelTo('2027-02-28 12:00 UTC');
    $purchase = $service->renewal($user);
    $service->confirmPayment($user, $purchase->id, creditReceipt($purchase, 'cad-renewal'));

    expect($service->current($user)->currency)->toBe('CAD');
    expect($service->current($user)->anniversary_day)->toBe(31);
    expect($service->current($user)->next_renewal_at)->toBe('2027-03-31 12:00:00');
    expect(app(CreditLedger::class)->balance($user))->toBe(1500);
    $this->assertDatabaseHas('commercial_credit_lots', ['currency' => 'CAD', 'amount_minor' => 1525]);
});

it('rejects wrong amounts, reused payments and cross-account callbacks without issuing credits', function (): void {
    $this->freezeTime();
    DB::table('commercial_credit_packages')->update(['purchasable' => true]);
    $user = User::factory()->create();
    $other = User::factory()->create();
    $service = app(RecurringSubscriptions::class);
    $purchase = $service->oneTime($user, 'starter', 'USD');
    $receipt = creditReceipt($purchase, 'capture-1');
    expect(fn () => $service->confirmPayment($user, $purchase->id, [...$receipt, 'amount_minor' => 1]))->toThrow(InvalidArgumentException::class);
    expect(fn () => $service->confirmPayment($other, $purchase->id, $receipt))->toThrow(InvalidArgumentException::class);
    $service->confirmPayment($user, $purchase->id, $receipt);
    expect(fn () => $service->confirmPayment($user, $purchase->id, [...$receipt, 'currency' => 'CAD']))->toThrow(InvalidArgumentException::class);
    $second = $service->oneTime($user, 'starter', 'USD');
    expect(fn () => $service->confirmPayment($user, $second->id, $receipt))->toThrow(InvalidArgumentException::class);

    expect(app(CreditLedger::class)->balance($user))->toBe(750);
    expect(app(CreditLedger::class)->balance($other))->toBe(0);
    $this->assertDatabaseCount('commercial_credit_entries', 1);
});

it('invalidates prepared renewals on pause and rolls back all effects if credit issuance fails', function (): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    $user = creditSubscriber();
    $service = app(RecurringSubscriptions::class);
    $this->travelTo('2027-02-28 12:00 UTC');
    $purchase = $service->renewal($user);
    $service->pause($user);
    expect(fn () => $service->confirmPayment($user, $purchase->id, creditReceipt($purchase, 'stale')))->toThrow(InvalidArgumentException::class);
    $resume = $service->resume($user);
    DB::table('users')->where('user_id', $user->getKey())->update(['suspended_at' => now()]);
    expect(fn () => $service->confirmPayment($user, $resume->id, creditReceipt($resume, 'suspended')))->toThrow(InvalidArgumentException::class);

    expect($service->current($user)->status)->toBe('paused');
    $this->assertDatabaseHas('commercial_credit_purchases', ['id' => $resume->id, 'status' => 'pending', 'credit_entry_id' => null]);
    expect(app(CreditLedger::class)->balance($user))->toBe(750);
});

it('recovers a verified capture once during suspension without resuming billing', function (): void {
    $this->freezeTime();
    $user = creditSubscriber();
    $service = app(RecurringSubscriptions::class);
    $service->pause($user);
    $resume = $service->resume($user);
    $receipt = creditReceipt($resume, 'captured-before-suspension');
    DB::table('users')->where('user_id', $user->getKey())->update(['suspended_at' => now()]);

    $confirmed = $service->recoverPayment($user, $resume->id, $receipt);
    $replayed = $service->recoverPayment($user, $resume->id, $receipt);

    expect($confirmed->status)->toBe('confirmed');
    expect($replayed->credit_entry_id)->toBe($confirmed->credit_entry_id);
    expect(app(CreditLedger::class)->balance($user))->toBe(1500);
    expect($user->fresh()->suspended_at)->not->toBeNull();
    expect($service->current($user)->status)->toBe('paused');
    $this->assertDatabaseHas('commercial_events', ['user_id' => $user->getKey(), 'action' => 'payment.recovered']);
});

it('keeps confirmed callback replays harmless after cancellation', function (): void {
    $this->freezeTime();
    DB::table('commercial_credit_packages')->update(['purchasable' => true]);
    $user = User::factory()->create();
    $service = app(RecurringSubscriptions::class);
    $purchase = $service->start($user, 'starter', 'USD');
    $receipt = creditReceipt($purchase, 'confirmed');
    $service->confirmPayment($user, $purchase->id, $receipt);
    $service->cancel($user);
    $service->confirmPayment($user, $purchase->id, $receipt);

    expect($service->current($user)->status)->toBe('cancelled');
    expect(app(CreditLedger::class)->balance($user))->toBe(750);
});

it('rejects expired initial purchases and malformed receipt times without partial activation', function (string $time): void {
    $this->travelTo('2027-01-01 12:00 UTC');
    DB::table('commercial_credit_packages')->update(['purchasable' => true]);
    $user = User::factory()->create();
    $service = app(RecurringSubscriptions::class);
    $purchase = $service->start($user, 'starter', 'USD');
    $this->travelTo('2027-01-01 12:16 UTC');
    $receipt = [...creditReceipt($purchase, 'invalid-time'), 'occurred_at' => $time];

    expect(fn () => $service->confirmPayment($user, $purchase->id, $receipt))->toThrow(InvalidArgumentException::class);
    expect($service->current($user)->status)->toBe('pending');
    expect(app(CreditLedger::class)->balance($user))->toBe(0);
})->with(['2027-01-01T12:16:00Z', '2027-01-01T11:59:59Z', '2027-02-30T12:00:00Z', 'now']);

it('uses the configured pause window and never starts paused or cancelled renewals', function (): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    $user = creditSubscriber();
    DB::table('commercial_settings')->update(['paused_price_days' => 2]);
    $service = app(RecurringSubscriptions::class);
    $service->pause($user);
    expect($service->current($user)->price_retained_until)->toBe('2027-02-02 12:00:00');
    expect(fn () => $service->renewal($user))->toThrow(InvalidArgumentException::class);
    $service->cancel($user);
    expect(fn () => $service->renewal($user))->toThrow(InvalidArgumentException::class);
    expect($service->current($user)->price_retained_until)->toBeNull();
});

it('does not lose grandfathering when the same package is submitted without a change', function (): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    $user = creditSubscriber();
    changeCreditPrice($user, 'starter', '20.00');
    $service = app(RecurringSubscriptions::class);
    $service->schedule($user, 'starter');
    expect($service->current($user)->scheduled_change)->toBeNull();
    $this->travelTo('2027-02-28 12:00 UTC');
    expect((int) $service->renewal($user)->amount_minor)->toBe(920);
});

it('preserves an explicitly confirmed currency change when a package change is scheduled afterwards', function (): void {
    $this->travelTo('2027-01-31 12:00 UTC');
    $user = creditSubscriber();
    $packages = app(CreditPackages::class);
    foreach (['starter', 'basic'] as $slug) {
        $packages->update($slug, $user->getKey(), ['revision' => app(CommercialSettings::class)->current()->revision,
            'purchasable' => true, 'prices' => ['USD' => ['one_time' => '10.00', 'recurring' => '9.20'], 'CAD' => ['one_time' => '17.00', 'recurring' => '15.25']]]);
    }
    app(BillingCurrencies::class)->recordVerifiedCountry($user, 'CA', 'paypal', 'proof');
    $service = app(RecurringSubscriptions::class);
    $service->changeCurrency($user, 'CAD', $packages->current('starter')->id, 1525);
    $service->schedule($user, 'basic');
    $this->travelTo('2027-02-28 12:00 UTC');
    $purchase = $service->renewal($user);

    expect($purchase->currency)->toBe('CAD');
    expect((int) $purchase->credits)->toBe(3750);
});
