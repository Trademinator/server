<?php

use App\Domain\Commercial\CommercialSettings;
use App\Domain\MarketData\MarketSubscriptionEntitlement;
use App\Models\Exchange;
use App\Models\User;
use Illuminate\Support\Facades\Http;

function commercialSettingsInput(): array
{
    return ['mode' => 'development', 'revision' => 2, 'tax_inclusive' => 0, 'public_api_enabled' => 1,
        'confirmation_days' => 7, 'grace_days' => 0, 'recovery_days' => 30, 'transition_days' => 30,
        'grandfather_existing' => 1, 'promotion_stacking' => 0, 'currencies' => 'USD', 'default_currency' => 'USD'];
}

function commercialSettingsOwner(): User
{
    $user = User::factory()->create();
    config(['operations.owner_uuid' => $user->user_id]);

    return $user;
}

it('requires an authenticated owner with a recent password confirmation', function (): void {
    $owner = commercialSettingsOwner();
    $this->get('/owner/commercial')->assertRedirectToRoute('login');
    $this->actingAs($owner)->get('/owner/commercial')->assertRedirectToRoute('password.confirm');
    $this->actingAs(User::factory()->create())->withSession(['auth.password_confirmed_at' => time()])
        ->put('/owner/commercial', commercialSettingsInput())->assertForbidden();
    $this->assertDatabaseCount('commercial_audit', 2);
});

it('installs a development catalogue with unrestricted existing market access and no billing', function (): void {
    $owner = commercialSettingsOwner();
    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])
        ->get('/owner/commercial')->assertOk()->assertSee('Development')->assertSee('Enterprise')->assertSee('5489.00')
        ->assertSee('Checkout disabled')->assertSee('catalog.initialized')->assertSee(route('owner.commercial.index'));
    $this->assertDatabaseHas('commercial_settings', array_diff_key(commercialSettingsInput(), ['currencies' => true]));
    expect(app(MarketSubscriptionEntitlement::class)->canSubscribe(User::factory()->create(), new Exchange, 'BTC/USD'))->toBeTrue();
    Http::assertNothingSent();
});

it('requires matching explicit confirmation and audits each mode change', function (string $mode): void {
    $owner = commercialSettingsOwner();
    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()]);
    $data = [...commercialSettingsInput(), 'mode' => $mode];
    $this->put('/owner/commercial', $data)->assertSessionHasErrors('confirm_mode');
    $this->assertDatabaseHas('commercial_settings', ['revision' => 2, 'mode' => 'development']);
    $this->put('/owner/commercial', [...$data, 'confirm_mode' => $mode, 'unexpected' => 'ignored'])->assertRedirectToRoute('owner.commercial.index');
    $this->assertDatabaseHas('commercial_settings', ['revision' => 3, 'mode' => $mode]);
    $this->assertDatabaseHas('commercial_audit', ['revision' => 3, 'actor_id' => $owner->user_id, 'action' => 'settings.updated']);
    $this->put('/owner/commercial', commercialSettingsInput())->assertSessionHasErrors('revision');
    $this->assertDatabaseCount('commercial_audit', 3);
    Http::assertNothingSent();
})->with(['private_beta', 'public_beta', 'production']);

it('publishes commercial changes immediately and leaves disabled currencies out of the catalogue', function (): void {
    $this->actingAs(commercialSettingsOwner())->withSession(['auth.password_confirmed_at' => time()]);
    $this->getJson('/api/v1/currencies')->assertJsonPath('currencies', ['CAD', 'USD']);
    $this->put('/owner/commercial', [...commercialSettingsInput(), 'currencies' => 'USD, cad', 'tax_inclusive' => 0])->assertSessionHasNoErrors();
    $this->getJson('/api/v1/currencies')->assertJsonPath('currencies', ['CAD', 'USD']);
    $this->getJson('/api/v1/plans/starter')->assertJsonPath('plan.pricing.tax_inclusive', false);
    $this->put('/owner/commercial', [...commercialSettingsInput(), 'revision' => 3, 'public_api_enabled' => 0])->assertSessionHasNoErrors();
    $this->getJson('/api/v1/plans')->assertNotFound();
    $this->get('/subscribe/starter')->assertNotFound();
    $this->assertDatabaseHas('commercial_currencies', ['code' => 'CAD', 'enabled' => false]);
});

it('rejects inconsistent settings without advancing the catalogue revision', function (array $changes, string $field): void {
    $this->actingAs(commercialSettingsOwner())->withSession(['auth.password_confirmed_at' => time()])
        ->put('/owner/commercial', [...commercialSettingsInput(), ...$changes])->assertSessionHasErrors($field);
    expect(app(CommercialSettings::class)->current()->revision)->toEqual(2);
    $this->assertDatabaseCount('commercial_currencies', 2);
})->with([
    [['tax_inclusive' => 1], 'tax_inclusive'],
    [['currencies' => 'USD,CAD', 'default_currency' => 'CAD'], 'default_currency'],
    [['currencies' => 'CAD'], 'currencies'],
    [['mode' => 'unsupported'], 'mode'],
    [['currencies' => 'USD,USD'], 'currencies.0'],
    [['confirmation_days' => 0], 'confirmation_days'],
    [['grace_days' => -1], 'grace_days'],
]);

it('previews public plans without exposing checkout or private terms', function (): void {
    $this->get('/subscribe/basic?language=es')->assertOk()->assertSee('Vista previa')->assertSee('46.00');
    $this->get('/subscribe/basic?currency=CAD')->assertNotFound();
    $this->get('/subscribe/unknown')->assertNotFound();
    $this->get('/subscribe/free')->assertNotFound();
    $this->get('/subscribe/basic?language[]=en')->assertNotFound();
    Http::assertNothingSent();
});
