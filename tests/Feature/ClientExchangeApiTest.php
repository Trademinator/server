<?php

use App\Models\ClientApiKey;
use App\Models\Exchange;
use App\Models\User;
use Illuminate\Support\Str;

function exchangeInformationBearer(): string
{
    $user = User::factory()->create();
    $secret = 'tmk_'.Str::random(64);
    ClientApiKey::query()->create([
        'user_id' => $user->getKey(),
        'label' => 'exchange-information-test',
        'prefix' => substr($secret, 0, 12),
        'secret_hash' => hash('sha256', $secret),
    ]);

    return $secret;
}

beforeEach(function () {
    config(['client.enabled' => true]);
});

it('requires the existing Client API authentication', function () {
    $this->getJson('/api/v1/client/exchanges')->assertUnauthorized();
    $this->withToken('tmk_'.Str::random(64))->getJson('/api/v1/client/exchanges')->assertUnauthorized();
    config(['client.enabled' => false]);
    $this->getJson('/api/v1/client/exchanges')->assertStatus(503)->assertJsonPath('error.code', 'client_api_disabled');
});

it('returns reviewed spot ceilings and public exchange identities without subscriptions or private configuration', function () {
    Exchange::query()->create(['name' => 'NDAX', 'class' => 'ndax', 'config' => '{"secret":"must-not-leak"}']);
    Exchange::query()->create(['name' => 'Bitso', 'class' => 'bitso', 'config' => '{"apiKey":"private"}']);
    $response = $this->withToken(exchangeInformationBearer())->getJson('/api/v1/client/exchanges')
        ->assertOk()->assertJsonPath('api_version', 1)
        ->assertJsonPath('exchanges.0.class', 'bitso')->assertJsonPath('exchanges.0.fees', null)
        ->assertJsonPath('exchanges.1.class', 'ndax')
        ->assertJsonPath('exchanges.1.fees.published_taker_ceiling', '0.002')
        ->assertJsonPath('exchanges.1.fees.published_maker_ceiling', '0.002')
        ->assertJsonPath('exchanges.1.fees.fee_side', 'quote')
        ->assertJsonPath('exchanges.1.fees.fee_side_quote_currencies', ['CAD'])
        ->assertJsonPath('exchanges.1.fees.scope', 'spot')
        ->assertJsonPath('exchanges.1.fees.percentage', true)
        ->assertJsonPath('exchanges.1.fees.source', 'https://ndax.io/en/fees')
        ->assertHeader('X-Trademinator-API-Version', '1');
    expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store')
        ->and($response->getContent())->not->toContain('must-not-leak')->not->toContain('apiKey');
    $this->assertDatabaseCount('market_subscriptions', 0);
});

it('does not invent a maker bound or fee denomination and reflects configuration changes', function () {
    Exchange::query()->create(['name' => 'Kraken', 'class' => 'kraken', 'config' => '{}']);
    $token = exchangeInformationBearer();
    $this->withToken($token)->getJson('/api/v1/client/exchanges')
        ->assertOk()->assertJsonPath('exchanges.0.fees.published_taker_ceiling', '0.008')
        ->assertJsonPath('exchanges.0.fees.published_maker_ceiling', null)
        ->assertJsonPath('exchanges.0.fees.fee_side', null);
    config(['exchange_fees.taker_overrides.kraken.rate' => '0.009']);
    $this->withToken($token)->getJson('/api/v1/client/exchanges')->assertOk()
        ->assertJsonPath('exchanges.0.fees.published_taker_ceiling', '0.009');
    config(['exchange_fees.taker_overrides.kraken.rate' => '1.0']);
    $this->withToken($token)->getJson('/api/v1/client/exchanges')->assertOk()
        ->assertJsonPath('exchanges.0.fees', null);
});
