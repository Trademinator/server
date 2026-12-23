<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

it('lists the six credit packages in display order with decimal prices and trusted Server links', function (): void {
    config(['client.enabled' => false, 'app.url' => 'https://server.example.test/']);
    DB::table('commercial_credit_packages')->update(['purchasable' => true]);

    $response = $this->getJson('https://untrusted.example.test/api/v1/plans')
        ->assertOk()->assertHeader('X-Trademinator-API-Version', '1')
        ->assertJsonPath('api_version', 1)
        ->assertJsonPath('plans.0.pricing.one_time', '10.00')
        ->assertJsonPath('plans.0.credits', 750)
        ->assertJsonPath('plans.1.subscribe_url', 'https://server.example.test/subscribe/basic');
    expect(array_column($response->json('plans'), 'slug'))->toBe([
        'starter', 'basic', 'advanced', 'professional', 'business', 'enterprise',
    ]);
    expect(array_column(array_column($response->json('plans'), 'pricing'), 'recurring'))->toBe([
        '9.20', '46.00', '92.00', '230.00', '460.00', '920.00',
    ]);
    $this->assertDatabaseCount('market_subscriptions', 0);
    Http::assertNothingSent();
});

it('localizes plan details per field without disclosing internal terms or polluting cached translations', function (): void {
    config(['app.url' => 'https://server.example.test']);
    DB::table('commercial_credit_packages')->where('slug', 'basic')->update([
        'translations' => json_encode([
            'en' => ['name' => 'Basic', 'description' => '3750 credits', 'features' => ['Paper trading']],
            'fr' => ['name' => 'Essentiel', 'features' => ['Simulation']],
            'es' => ['description' => '3750 créditos'],
        ], JSON_THROW_ON_ERROR),
    ]);

    $this->getJson('/api/v1/plans/basic?language=fr&billing_period=recurring')->assertOk()
        ->assertExactJson(['api_version' => 1, 'plan' => [
            'slug' => 'basic', 'version' => 1, 'name' => 'Essentiel', 'description' => '3750 credits',
            'feature_descriptions' => ['Simulation'], 'credits' => 3750, 'price_id' => DB::table('commercial_credit_prices')->where('package_slug', 'basic')->value('id'), 'recurring_interval' => 'monthly',
            'pricing' => ['currency' => 'USD', 'tax_inclusive' => false, 'recurring' => '46.00'],
            'purchasable' => false, 'subscribe_url' => null,
        ]]);
    $this->getJson('/api/v1/plans/basic?language=es&billing_period=one_time')->assertOk()
        ->assertJsonPath('plan.name', 'Basic')->assertJsonPath('plan.description', '3750 créditos')
        ->assertJsonPath('plan.feature_descriptions', ['Paper trading'])
        ->assertJsonPath('plan.pricing.one_time', '50.00')->assertJsonMissingPath('plan.pricing.recurring');
});

it('returns only current prices after a revision invalidates warmed public lists and details', function (): void {
    $this->getJson('/api/v1/plans')->assertOk()->assertJsonPath('plans.0.pricing.one_time', '10.00');
    $terms = (array) DB::table('commercial_credit_prices')->where('package_slug', 'starter')->first();
    DB::table('commercial_credit_prices')->insert(array_replace($terms, [
        'id' => (string) Str::uuid7(), 'version' => 2, 'prices' => '{"USD":{"one_time":"12.00","recurring":"10.50"}}',
    ]));
    DB::table('commercial_credit_packages')->where('slug', 'starter')->update(['current_version' => 2]);
    DB::table('commercial_settings')->increment('revision');

    $this->getJson('/api/v1/plans/starter')->assertOk()->assertJsonPath('plan.version', 2)->assertJsonPath('plan.pricing.one_time', '12.00');
    $this->getJson('/api/v1/plans')->assertOk()->assertJsonCount(6, 'plans')->assertJsonPath('plans.0.pricing.recurring', '10.50');
});

it('excludes legacy access plans regardless of their publication metadata', function (array $change): void {
    DB::table('commercial_plans')->where('slug', 'solo')->update($change);

    $this->getJson('/api/v1/plans')->assertOk()->assertJsonCount(6, 'plans')->assertJsonMissing(['slug' => 'solo']);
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
    DB::table('commercial_currencies')->insert(['code' => 'EUR', 'enabled' => false]);
    DB::table('commercial_credit_prices')->where('package_slug', 'basic')->update([
        'prices' => '{"USD":{"one_time":"50.00","recurring":"46.00"},"CAD":{"one_time":"75.00","recurring":"69.00"}}',
    ]);
    DB::table('commercial_settings')->update(['tax_inclusive' => true]);

    $this->getJson('/api/v1/currencies')->assertOk()->assertExactJson([
        'api_version' => 1, 'default_currency' => 'USD', 'currencies' => ['CAD', 'USD'],
    ]);
    $this->getJson('/api/v1/plans?currency=CAD')->assertOk()->assertJsonCount(1, 'plans')
        ->assertJsonPath('plans.0.slug', 'basic')->assertJsonPath('plans.0.pricing.currency', 'CAD')
        ->assertJsonPath('plans.0.pricing.tax_inclusive', false)->assertJsonPath('plans.0.pricing.one_time', '75.00');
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
