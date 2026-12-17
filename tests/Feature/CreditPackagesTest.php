<?php

use App\Domain\Commercial\BillingCurrencies;
use App\Domain\Commercial\CommercialSettings;
use App\Domain\Commercial\CreditPackages;
use App\Domain\Commercial\RecurringSubscriptions;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

function packageOwner(): User
{
    $user = User::factory()->create();
    config(['operations.owner_uuid' => $user->getKey()]);

    return $user;
}

function packageInput(): array
{
    return ['revision' => app(CommercialSettings::class)->current()->revision, 'purchasable' => true,
        'prices' => ['USD' => ['one_time' => '10.00', 'recurring' => null], 'CAD' => ['one_time' => '17.00', 'recurring' => '14.75']]];
}

it('installs exactly six fixed packages with reference USD prices and no invented CAD prices', function (): void {
    $this->getJson('/api/v1/plans')->assertOk()->assertJsonCount(6, 'plans')
        ->assertJsonPath('plans.0.credits', 750)->assertJsonPath('plans.5.credits', 75000)
        ->assertJsonPath('plans.0.pricing.one_time', '10.00')->assertJsonPath('plans.0.pricing.recurring', '9.20')
        ->assertJsonPath('plans.0.purchasable', false)->assertJsonMissingPath('plans.0.market_slots');
    $this->getJson('/api/v1/plans?currency=CAD')->assertOk()->assertJsonCount(0, 'plans');
    $this->getJson('/api/v1/currencies')->assertOk()->assertJsonPath('currencies', ['CAD', 'USD']);
    $user = User::factory()->create();
    foreach (['starter', 'micro', 'custom', 'solo'] as $slug) {
        expect(fn () => app(RecurringSubscriptions::class)->start($user, $slug, 'USD'))->toThrow(InvalidArgumentException::class);
    }
    $this->assertDatabaseCount('commercial_credit_packages', 6);
    $this->assertDatabaseCount('commercial_credit_purchases', 0);
});

it('requires owner authorization and recent password confirmation to edit prices', function (): void {
    $owner = packageOwner();
    $url = route('owner.commercial.packages.edit', 'starter');
    $this->get($url)->assertRedirectToRoute('login');
    $this->actingAs($owner)->get($url)->assertRedirectToRoute('password.confirm');
    $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => time()])
        ->put(route('owner.commercial.packages.update', 'starter'), packageInput())->assertForbidden();
    $this->assertDatabaseCount('commercial_credit_prices', 6);
});

it('saves independent currency prices and prefills an omitted recurring price with the configured discount', function (): void {
    $owner = packageOwner();
    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()]);
    $this->get(route('owner.commercial.packages.edit', 'starter'))->assertOk()->assertSee('750 credits')->assertSee('USD')->assertSee('CAD');
    $input = packageInput();
    $this->put(route('owner.commercial.packages.update', 'starter'), $input)->assertSessionHasNoErrors()->assertRedirectToRoute('owner.commercial.index');
    $this->getJson('/api/v1/plans/starter')->assertOk()->assertJsonPath('plan.pricing.recurring', '9.20')->assertJsonPath('plan.purchasable', true);
    $this->getJson('/api/v1/plans/starter?currency=CAD')->assertOk()->assertJsonPath('plan.pricing.one_time', '17.00')->assertJsonPath('plan.pricing.recurring', '14.75');
    $this->assertDatabaseHas('commercial_audit', ['actor_id' => $owner->getKey(), 'action' => 'credit_package.updated']);
    $this->assertDatabaseHas('commercial_credit_prices', ['package_slug' => 'starter', 'version' => 2, 'grandfather_existing' => true]);
    $this->put(route('owner.commercial.packages.update', 'starter'), $input)->assertSessionHasErrors('revision');
    $this->assertDatabaseCount('commercial_credit_prices', 7);
});

it('does not reprice existing packages merely because the default discount changes', function (): void {
    $owner = packageOwner();
    DB::table('commercial_settings')->update(['recurring_discount_bps' => 1250]);
    expect(app(CreditPackages::class)->amount(app(CreditPackages::class)->current('starter', false), 'USD', 'recurring'))->toBe(920);
    app(CreditPackages::class)->update('starter', $owner->getKey(), packageInput());
    $this->getJson('/api/v1/plans/starter')->assertOk()->assertJsonPath('plan.pricing.recurring', '8.75');
});

it('rejects invalid package writes without modifying price history', function (array $changes, string $error): void {
    $this->actingAs(packageOwner())->withSession(['auth.password_confirmed_at' => time()]);
    $this->put(route('owner.commercial.packages.update', 'starter'), array_replace_recursive(packageInput(), $changes))->assertSessionHasErrors($error);
    $this->assertDatabaseCount('commercial_credit_prices', 6);
})->with([
    [['credits' => 500], 'credits'],
    [['prices' => ['USD' => ['one_time' => '-10.00']]], 'prices.USD.one_time'],
    [['prices' => ['USD' => ['one_time' => '0.00']]], 'prices'],
    [['prices' => ['USD' => ['one_time' => '10.000']]], 'prices.USD.one_time'],
    [['prices' => ['EUR' => ['one_time' => '10.00']]], 'prices'],
    [['prices' => ['CAD' => ['one_time' => null, 'recurring' => '1.00']]], 'prices.CAD.one_time'],
    [['prices' => ['USD' => ['one_time' => null, 'recurring' => null]]], 'prices'],
]);

it('uses verified billing-country mappings and always permits USD', function (): void {
    $user = User::factory()->create();
    $countries = app(BillingCurrencies::class);
    expect($countries->eligible($user))->toBe(['USD']);
    $countries->recordVerifiedCountry($user, 'CA', 'paypal', 'address-proof');
    expect($countries->eligible($user))->toBe(['CAD', 'USD']);
    $countries->recordVerifiedCountry($user, 'MX', 'stripe', 'another-proof');
    expect($countries->eligible($user))->toBe(['USD']);
    DB::table('commercial_currencies')->insert(['code' => 'MXN', 'enabled' => true, 'billing_countries' => '["MX"]']);
    expect($countries->eligible($user))->toBe(['MXN', 'USD']);
    $countries->recordVerifiedCountry($user, 'CA', 'stripe', 'canadian-proof');
    expect($countries->eligible($user))->toBe(['CAD', 'USD']);
});

it('audits owner policy and country mappings and refuses restricting USD', function (): void {
    $owner = packageOwner();
    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()]);
    $settings = (array) app(CommercialSettings::class)->current();
    unset($settings['id'], $settings['updated_at']);
    $input = [...$settings, 'currencies' => ['USD', 'CAD', 'MXN'], 'country_mappings' => ['CAD' => 'CA', 'MXN' => 'MX'],
        'recurring_discount_bps' => 1000, 'paused_price_days' => 10];
    $this->put(route('owner.commercial.update'), $input)->assertSessionHasNoErrors();
    $this->assertDatabaseHas('commercial_settings', ['recurring_discount_bps' => 1000, 'paused_price_days' => 10]);
    $this->assertDatabaseHas('commercial_currencies', ['code' => 'MXN', 'billing_countries' => '["MX"]']);
    $input['revision']++;
    $this->put(route('owner.commercial.update'), [...$input, 'country_mappings' => ['USD' => 'CA']])->assertSessionHasErrors('country_mappings');
    $this->put(route('owner.commercial.update'), [...$input, 'currencies' => ['CAD']])->assertSessionHasErrors('currencies');
    $this->assertDatabaseHas('commercial_currencies', ['code' => 'USD', 'enabled' => true]);
});

it('does not create arbitrary packages through the owner UI or the purchase boundary', function (): void {
    $this->actingAs(packageOwner())->withSession(['auth.password_confirmed_at' => time()]);
    $this->get(route('owner.commercial.packages.edit', 'micro'))->assertNotFound();
    $this->put(route('owner.commercial.packages.update', 'custom'), packageInput())->assertNotFound();
    $this->assertDatabaseCount('commercial_credit_packages', 6);
    Http::assertNothingSent();
});
