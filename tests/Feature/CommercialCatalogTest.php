<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

it('lists the eight public plans in display order with decimal prices and trusted Server links', function (): void {
    config(['client.enabled' => false, 'app.url' => 'https://server.example.test/']);

    $response = $this->getJson('https://untrusted.example.test/api/v1/plans')
        ->assertOk()->assertHeader('X-Trademinator-API-Version', '1')
        ->assertJsonPath('api_version', 1)
        ->assertJsonPath('plans.0.pricing.monthly', '0.00')
        ->assertJsonPath('plans.0.features.live_trading', false)
        ->assertJsonPath('plans.0.subscribe_url', null)
        ->assertJsonPath('plans.2.subscribe_url', 'https://server.example.test/subscribe/basic');
    expect(array_column($response->json('plans'), 'slug'))->toBe([
        'free', 'solo', 'basic', 'starter', 'standard', 'professional', 'advanced', 'enterprise',
    ]);
    expect(array_column(array_column($response->json('plans'), 'pricing'), 'annual'))->toBe([
        '0.00', '54.89', '164.67', '274.45', '548.90', '1372.25', '2744.50', '5489.00',
    ]);
    $this->assertDatabaseCount('market_subscriptions', 0);
    Http::assertNothingSent();
});

it('localizes plan details per field without disclosing internal terms or polluting cached translations', function (): void {
    config(['app.url' => 'https://server.example.test']);
    DB::table('commercial_plans')->where('slug', 'basic')->update([
        'translations' => json_encode([
            'en' => ['name' => 'Basic', 'description' => 'Three markets', 'features' => ['Paper trading']],
            'fr' => ['name' => 'Essentiel', 'features' => ['Simulation']],
            'es' => ['description' => 'Tres mercados'],
        ], JSON_THROW_ON_ERROR),
    ]);

    $this->getJson('/api/v1/plans/basic?language=fr&billing_period=annual')->assertOk()
        ->assertExactJson(['api_version' => 1, 'plan' => [
            'slug' => 'basic', 'version' => 1, 'name' => 'Essentiel', 'description' => 'Three markets',
            'feature_descriptions' => ['Simulation'], 'market_slots' => 3, 'monthly_onboardings' => 3,
            'pricing' => ['currency' => 'USD', 'tax_inclusive' => false, 'annual' => '164.67'],
            'features' => ['paper_trading' => true, 'live_trading' => true],
            'purchasable' => true, 'subscribe_url' => 'https://server.example.test/subscribe/basic?language=fr',
        ]]);
    $this->getJson('/api/v1/plans/basic?language=es&billing_period=monthly')->assertOk()
        ->assertJsonPath('plan.name', 'Basic')->assertJsonPath('plan.description', 'Tres mercados')
        ->assertJsonPath('plan.feature_descriptions', ['Paper trading'])
        ->assertJsonPath('plan.pricing.monthly', '14.97')->assertJsonMissingPath('plan.pricing.annual');
});

it('returns only current prices after a revision invalidates warmed public lists and details', function (): void {
    $this->getJson('/api/v1/plans')->assertOk()->assertJsonPath('plans.1.pricing.monthly', '4.99');
    $plan = DB::table('commercial_plans')->where('slug', 'solo')->first();
    $terms = (array) DB::table('commercial_plan_versions')->where('plan_id', $plan->id)->first();
    DB::table('commercial_plan_versions')->insert(array_replace($terms, [
        'id' => (string) Str::uuid7(), 'version' => 2, 'prices' => '{"USD":{"monthly":"6.25","annual":"63.95"}}',
    ]));
    DB::table('commercial_plans')->where('id', $plan->id)->update(['current_version' => 2]);
    DB::table('commercial_settings')->increment('revision');

    $this->getJson('/api/v1/plans/solo')->assertOk()->assertJsonPath('plan.version', 2)->assertJsonPath('plan.pricing.monthly', '6.25');
    $this->getJson('/api/v1/plans')->assertOk()->assertJsonCount(8, 'plans')->assertJsonPath('plans.1.pricing.annual', '63.95');
});

it('excludes private and inactive plans from lists and returns 404 on direct lookup', function (array $change): void {
    DB::table('commercial_plans')->where('slug', 'solo')->update($change);

    $this->getJson('/api/v1/plans')->assertOk()->assertJsonCount(7, 'plans')->assertJsonMissing(['slug' => 'solo']);
    $this->getJson('/api/v1/plans/solo')->assertNotFound()->assertJsonPath('error.code', 'not_found');
})->with([
    'private' => [['is_public' => false]],
    'draft' => [['status' => 'draft']],
    'discontinued' => [['status' => 'discontinued']],
    'archived' => [['status' => 'archived']],
]);

it('returns 404 on every public catalog route when publication is disabled', function (): void {
    $this->getJson('/api/v1/plans')->assertOk();
    DB::table('commercial_settings')->update(['public_api_enabled' => false]);

    foreach (['plans', 'plans/basic', 'currencies'] as $path) {
        $this->getJson('/api/v1/'.$path)->assertNotFound()->assertJsonPath('error.code', 'not_found');
    }
});

it('lists enabled currencies and returns only plans with configured prices in the selected currency', function (): void {
    DB::table('commercial_currencies')->insert([['code' => 'CAD', 'enabled' => true], ['code' => 'EUR', 'enabled' => false]]);
    $id = DB::table('commercial_plans')->where('slug', 'basic')->value('id');
    DB::table('commercial_plan_versions')->where('plan_id', $id)->update([
        'prices' => '{"USD":{"monthly":"14.97","annual":"164.67"},"CAD":{"monthly":"19.59","annual":"190.50"}}',
    ]);
    DB::table('commercial_settings')->update(['tax_inclusive' => true]);

    $this->getJson('/api/v1/currencies')->assertOk()->assertExactJson([
        'api_version' => 1, 'default_currency' => 'USD', 'currencies' => ['CAD', 'USD'],
    ]);
    $this->getJson('/api/v1/plans?currency=CAD')->assertOk()->assertJsonCount(1, 'plans')
        ->assertJsonPath('plans.0.slug', 'basic')->assertJsonPath('plans.0.pricing.currency', 'CAD')
        ->assertJsonPath('plans.0.pricing.tax_inclusive', true)->assertJsonPath('plans.0.pricing.monthly', '19.59');
    $this->getJson('/api/v1/plans/solo?currency=CAD')->assertNotFound();
    $this->getJson('/api/v1/plans?currency=EUR')->assertUnprocessable()->assertJsonValidationErrors('currency');
});

it('returns 422 JSON for invalid plan filters even without an Accept header', function (): void {
    $this->get('/api/v1/plans?currency[]=USD&language=de&billing_period=weekly')
        ->assertUnprocessable()->assertJsonPath('message', 'Invalid plan filters.')
        ->assertJsonValidationErrors(['currency', 'language', 'billing_period']);
});

it('returns 429 after sixty public reads across endpoints without consuming another IP allowance', function (): void {
    $this->freezeTime();
    for ($i = 0; $i < 60; $i++) {
        $this->getJson('/api/v1/currencies')->assertOk();
    }

    $this->getJson('/api/v1/plans/basic')->assertTooManyRequests()->assertHeader('Retry-After', '60');
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.55'])->getJson('/api/v1/plans')->assertOk();
});
