<?php

use App\Domain\MarketData\ExchangeMarketRules;
use App\Models\ClientApiKey;
use App\Models\Exchange;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
    $this->travelTo(Carbon::parse('2026-12-12 12:00:00', 'UTC'));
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
        ->assertJsonPath('exchanges.0.spot_fee_convention.symbols', ['XRP/USD'])
        ->assertJsonPath('exchanges.0.spot_fee_convention.fee_side', 'get')
        ->assertJsonPath('exchanges.0.spot_fee_convention.evidence_status', 'documented_examples')
        ->assertJsonPath('exchanges.0.spot_fee_convention.source', 'https://docs.bitso.com/bitso-api/docs/user-trades')
        ->assertJsonPath('exchanges.1.spot_fee_convention', null)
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

it('publishes scoped Bitso denomination independently of the training fee overrides', function () {
    Exchange::query()->create(['name' => 'Bitso', 'class' => 'bitso', 'config' => '{}']);
    $token = exchangeInformationBearer();

    expect(config('exchange_fees.taker_overrides.bitso'))->toBeNull();
    $response = $this->withToken($token)->getJson('/api/v1/client/exchanges')
        ->assertOk()->assertJsonPath('exchanges.0.fees', null)
        ->assertJsonPath('exchanges.0.spot_fee_convention.symbols', ['XRP/USD'])
        ->assertJsonPath('exchanges.0.spot_fee_convention.percentage', true);
    expect($response->json('exchanges.0.spot_fee_convention'))->not->toHaveKey('published_taker_ceiling');

    foreach ([
        ['symbols', ['*']],
        ['symbols', ['XRP/USD', 'XRP/USD']],
        ['fee_side', 'unknown'],
        ['percentage', false],
        ['evidence_status', 'controlled_live'],
        ['reviewed_at', '2026-12-13'],
        ['source', 'http://example.com'],
    ] as [$field, $value]) {
        $original = config('exchange_fees.spot_fee_conventions.bitso');
        config(['exchange_fees.spot_fee_conventions.bitso.'.$field => $value]);
        $this->withToken($token)->getJson('/api/v1/client/exchanges')
            ->assertOk()->assertJsonPath('exchanges.0.spot_fee_convention', null);
        config(['exchange_fees.spot_fee_conventions.bitso' => $original]);
    }
});

it('publishes reviewed Crypto.com ETH/USD received fee convention separately from existing taker ceiling', function () {
    $this->travelTo(Carbon::parse('2026-12-14 12:00:00', 'UTC'));
    Exchange::query()->create(['name' => 'Crypto.com', 'class' => 'cryptocom', 'config' => '{}']);
    $this->withToken(exchangeInformationBearer())->getJson('/api/v1/client/exchanges')
        ->assertOk()->assertJsonPath('exchanges.0.class', 'cryptocom')
        ->assertJsonPath('exchanges.0.fees.published_taker_ceiling', '0.005')
        ->assertJsonPath('exchanges.0.fees.published_maker_ceiling', null)
        ->assertJsonPath('exchanges.0.spot_fee_convention.symbols', ['ETH/USD'])
        ->assertJsonPath('exchanges.0.spot_fee_convention.percentage', true)
        ->assertJsonPath('exchanges.0.spot_fee_convention.fee_side', 'get')
        ->assertJsonPath('exchanges.0.spot_fee_convention.evidence_status', 'documented_examples');
});

it('publishes the Bitso paper convention without extending live qualification or supplying guessed rates', function () {
    $this->travelTo(Carbon::parse('2026-12-28 12:00:00', 'UTC'));
    Exchange::query()->create(['name' => 'Bitso', 'class' => 'bitso', 'config' => '{"secret":"private"}']);
    $response = $this->withToken(exchangeInformationBearer())->getJson('/api/v1/client/exchanges')
        ->assertOk()->assertJsonPath('exchanges.0.fees', null)
        ->assertJsonPath('exchanges.0.spot_fee_convention.symbols', ['XRP/USD'])
        ->assertJsonPath('exchanges.0.paper_spot_fee_convention.scope', 'spot')
        ->assertJsonPath('exchanges.0.paper_spot_fee_convention.usage', 'paper_only')
        ->assertJsonPath('exchanges.0.paper_spot_fee_convention.evidence_status', 'simulation_assumption')
        ->assertJsonPath('exchanges.0.paper_spot_fee_convention.fee_side', 'get')
        ->assertJsonPath('exchanges.0.paper_spot_fee_convention.percentage', true);
    expect($response->json('exchanges.0.paper_spot_fee_convention.symbols'))
        ->toContain('ATOM/USD', 'BTC/USD', 'BTC/MXN', 'ETH/USD', 'SOL/MXN', 'USDT/ARS', 'XRP/USD');
    expect($response->json('exchanges.0.paper_spot_fee_convention'))->not->toHaveKey('published_taker_ceiling');
    expect($response->getContent())->not->toContain('"secret"');
    expect($response->headers->get('Cache-Control'))->toContain('private')->toContain('no-store');
});

it('fails closed on malformed or future paper fee evidence and reflects removal immediately', function () {
    $this->travelTo(Carbon::parse('2026-12-28 12:00:00', 'UTC'));
    Exchange::query()->create(['name' => 'Bitso', 'class' => 'bitso', 'config' => '{}']);
    $token = exchangeInformationBearer();
    $original = config('exchange_fees.paper_spot_fee_conventions.bitso');
    foreach ([['symbols', ['*']], ['symbols', ['ATOM/USD', 'ATOM/USD']], ['fee_side', 'unknown'],
        ['percentage', false], ['evidence_status', 'controlled_live'], ['reviewed_at', '2026-12-29'],
        ['source', 'http://example.com'], ['additional_source', null]] as [$field, $value]) {
        config(['exchange_fees.paper_spot_fee_conventions.bitso' => array_replace($original, [$field => $value])]);
        $this->withToken($token)->getJson('/api/v1/client/exchanges')->assertOk()
            ->assertJsonPath('exchanges.0.paper_spot_fee_convention', null)
            ->assertJsonPath('exchanges.0.spot_fee_convention.symbols', ['XRP/USD']);
    }
    config(['exchange_fees.paper_spot_fee_conventions.bitso' => null]);
    $this->withToken($token)->getJson('/api/v1/client/exchanges')->assertOk()
        ->assertJsonPath('exchanges.0.paper_spot_fee_convention', null);
});

it('denies revoked credentials and suspended accounts access to paper fee evidence', function () {
    $token = exchangeInformationBearer();
    $key = ClientApiKey::query()->where('secret_hash', hash('sha256', $token))->firstOrFail();
    $key->user->forceFill(['suspended_at' => now()])->save();
    $this->withToken($token)->getJson('/api/v1/client/exchanges')->assertForbidden()
        ->assertJsonPath('error.code', 'account_unavailable');
    $key->forceFill(['revoked_at' => now()])->save();
    $this->withToken($token)->getJson('/api/v1/client/exchanges')->assertUnauthorized();
});

it('keeps Crypto.com and Kraken fee assumptions scoped to paper trading', function () {
    $this->travelTo(Carbon::parse('2026-12-28 12:00:00', 'UTC'));
    foreach (['cryptocom', 'kraken'] as $class) {
        Exchange::query()->create(['name' => $class, 'class' => $class, 'config' => '{}']);
    }
    $result = $this->withToken(exchangeInformationBearer())->getJson('/api/v1/client/exchanges')->assertOk();
    $rows = collect($result->json('exchanges'))->keyBy('class');
    foreach (['cryptocom' => 'get', 'kraken' => 'give'] as $id => $side) {
        $policy = $rows[$id]['paper_spot_fee_convention'];
        expect($policy['fee_side'])->toBe($side)
            ->and($policy['usage'])->toBe('paper_only')
            ->and($policy['symbols'])->toContain('BTC/USD')->not->toContain('*');
    }
    expect($rows['kraken']['spot_fee_convention'])->toBeNull()
        ->and($rows['cryptocom']['spot_fee_convention']['symbols'])->toBe(['ETH/USD']);
});

it('publishes the Crypto.com USD floor and leaves unverified CAD notionals unknown', function () {
    foreach (['cryptocom', 'kraken', 'ndax'] as $class) {
        Exchange::query()->create(['name' => $class, 'class' => $class, 'config' => '{}']);
    }
    $this->withToken(exchangeInformationBearer())->getJson('/api/v1/client/exchanges')->assertOk()
        ->assertJsonPath('exchanges.0.paper_spot_minimum.minimum_usd', '1')
        ->assertJsonPath('exchanges.0.paper_spot_minimum.usage', 'paper_only')
        ->assertJsonPath('exchanges.1.paper_spot_minimum', null)
        ->assertJsonPath('exchanges.2.paper_spot_minimum.model', 'unverified_notional')
        ->assertJsonPath('exchanges.2.paper_spot_minimum.minimum_cost', null);
});

it('filters invalid and unscoped NDAX minimums', function () {
    Exchange::query()->create(['name' => 'NDAX', 'class' => 'ndax', 'config' => '{}']);
    $fixture = ['source' => 'https://ndax.io/fixture', 'reviewed_at' => '2025-01-01', 'minimum_cost' => '2.3'];
    config(['exchange_fees.ndax_paper_minimums' => [
        'TEST/CAD' => $fixture, '*/CAD' => $fixture, 'TEST/USD' => $fixture,
        'ZERO/CAD' => ['minimum_cost' => '0'] + $fixture,
        'FAKE/CAD' => ['source' => 'https://example.org'] + $fixture,
        'FUTURE/CAD' => ['reviewed_at' => '2099-01-01'] + $fixture,
    ]]);
    $response = $this->withToken(exchangeInformationBearer())->getJson('/api/v1/client/exchanges')->assertOk();
    expect($response->json('exchanges.0.paper_spot_minimum.verified_pairs'))->toEqual(['TEST/CAD' => $fixture]);
});

it('returns scoped minimum cost conditions only through the authenticated market rules API', function () {
    Exchange::query()->create(['name' => 'NDAX', 'class' => 'ndax', 'config' => '{}']);
    $this->app->instance(ExchangeMarketRules::class, new class extends ExchangeMarketRules
    {
        protected function ccxtMarkets(string $exchange): array
        {
            return ['ETH/CAD' => ['active' => true, 'spot' => true, 'limits' => ['amount' => ['min' => '0.0001']],
                'precision' => ['amount' => '0.000001', 'price' => '0.01']]];
        }
    });
    $url = '/api/v1/client/exchange-market-rules?exchange=ndax&symbol=ETH%2FCAD';
    $this->getJson($url)->assertUnauthorized();
    $this->assertDatabaseCount('exchange_market_rule_fallbacks', 0);
    $this->withToken(exchangeInformationBearer())->getJson($url)->assertOk()
        ->assertJsonPath('minimum_cost_condition', 'unknown')->assertJsonPath('complete', false);
    $table = DB::table('exchange_market_rule_fallbacks')->where('symbol', 'ETH/CAD');
    $table->update(['quantity_only' => true, 'source_url' => 'https://ndax.io/test-evidence']);
    $this->getJson($url)->assertOk()->assertJsonPath('minimum_cost_condition', 'unknown');
    $table->update(['reviewed_at' => now()]);
    $this->getJson($url)->assertOk()->assertJsonPath('exchange', 'ndax')->assertJsonPath('symbol', 'ETH/CAD')
        ->assertJsonPath('minimum_cost_condition', 'quantity_only')->assertJsonPath('complete', true)
        ->assertJsonPath('rules.cost_min.value', null)->assertJsonPath('rules.cost_min.source', 'server_fallback')
        ->assertJsonPath('rules.cost_min.reviewed_at', '2026-12-12');
    $table->update(['value' => '5']);
    $this->getJson($url)->assertOk()->assertJsonPath('minimum_cost_condition', 'unknown')->assertJsonPath('complete',false);
});
