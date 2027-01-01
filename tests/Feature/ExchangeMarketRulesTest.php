<?php

use App\Domain\MarketData\ExchangeMarketRules;
use App\Models\Exchange;
use Illuminate\Support\Facades\DB;

it('prefers CCXT, persists null gaps, accepts owner fallback and never overwrites it', function () {
    Exchange::query()->create(['name' => 'Bitso', 'class' => 'bitso', 'config' => '{}']);
    $resolver = new class extends ExchangeMarketRules
    {
        public array $market = [
            'spot' => true, 'active' => true,
            'limits' => ['amount' => ['min' => 1e-8], 'cost' => ['min' => null]],
            'precision' => ['amount' => '0.0001', 'price' => '0.01'],
        ];

        protected function ccxtMarkets(string $exchange): array
        {
            return ['ATOM/USD' => $this->market];
        }
    };
    $first = $resolver->resolve('bitso', 'ATOM/USD');
    expect($first['rules']['amount_min'])->toBe(['value' => '0.00000001', 'source' => 'ccxt'])
        ->and($first['rules']['cost_min']['source'])->toBe('pending_admin');
    $this->assertDatabaseHas('exchange_market_rule_fallbacks', [
        'exchange' => 'bitso', 'symbol' => 'ATOM/USD', 'rule' => 'cost_min', 'value' => null,
    ]);
    DB::table('exchange_market_rule_fallbacks')->where('exchange', 'bitso')->where('symbol', 'ATOM/USD')
        ->where('rule', 'cost_min')->update(['value' => 12]);
    expect($resolver->resolve('bitso', 'ATOM/USD')['rules']['cost_min'])
        ->toBe(['value' => '12', 'source' => 'server_fallback']);
    $resolver->market['limits']['cost']['min'] = '15';
    expect($resolver->resolve('bitso', 'ATOM/USD')['rules']['cost_min'])
        ->toBe(['value' => '15', 'source' => 'ccxt']);
    $this->assertDatabaseCount('exchange_market_rule_fallbacks', 1);
});

it('rejects unknown markets without inserting null rows', function () {
    Exchange::query()->create(['name' => 'Bitso', 'class' => 'bitso', 'config' => '{}']);
    $resolver = new class extends ExchangeMarketRules
    {
        protected function ccxtMarkets(string $exchange): array
        {
            return [];
        }
    };
    expect(fn () => $resolver->resolve('bitso', 'UNKNOWN/USD'))->toThrow(InvalidArgumentException::class);
    $this->assertDatabaseCount('exchange_market_rule_fallbacks', 0);
});
