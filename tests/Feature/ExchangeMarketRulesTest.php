<?php

use App\Domain\MarketData\ExchangeMarketRules;
use App\Models\Exchange;
use App\Models\User;
use App\Notifications\MissingExchangeRuleNotice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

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

it('notifies verified owners once per newly discovered rule even across repeated requests', function () {
    Notification::fake();
    $primary = User::factory()->create(['email_verified_at' => now()]);
    $secondary = User::factory()->create(['email_verified_at' => now()]);
    $customer = User::factory()->create();
    config(['operations.owner_uuid' => $primary->getKey(), 'operations.owner_uuids' => [$secondary->getKey()]]);
    Exchange::query()->create(['name' => 'Bitso', 'class' => 'bitso', 'config' => '{}']);

    $resolver = new class extends ExchangeMarketRules
    {
        public array $market = [
            'spot' => true, 'active' => true,
            'limits' => ['amount' => ['min' => '0.1'], 'cost' => ['min' => null]],
            'precision' => ['amount' => '0.0001', 'price' => '0.01'],
        ];

        protected function ccxtMarkets(string $exchange): array
        {
            return ['ATOM/USD' => $this->market];
        }
    };

    $resolver->resolve('bitso', 'ATOM/USD');
    $resolver->resolve('bitso', 'ATOM/USD');
    Notification::assertSentToTimes($primary, MissingExchangeRuleNotice::class, 1);
    Notification::assertSentToTimes($secondary, MissingExchangeRuleNotice::class, 1);
    Notification::assertNotSentTo($customer, MissingExchangeRuleNotice::class);
    Notification::assertSentTo($primary, MissingExchangeRuleNotice::class, function ($notice, $channels) use ($primary) {
        return $channels === ['database', 'mail']
            && $notice->exchange === 'bitso' && $notice->symbol === 'ATOM/USD'
            && $notice->rule === 'cost_min'
            && str_contains($notice->toMail($primary)->actionUrl, '/owner/market-rule-fallbacks');
    });
    $this->assertDatabaseCount('exchange_market_rule_fallbacks', 1);

    // A newly unavailable rule is a new notification, not a resend for the old rule.
    $resolver->market['precision']['price'] = null;
    $resolver->resolve('bitso', 'ATOM/USD');
    Notification::assertSentToTimes($primary, MissingExchangeRuleNotice::class, 2);
    $this->assertDatabaseCount('exchange_market_rule_fallbacks', 2);
});

it('does not notify unverified owners or customers', function () {
    Notification::fake();
    $owner = User::factory()->unverified()->create();
    config(['operations.owner_uuid' => $owner->getKey(), 'operations.owner_uuids' => []]);
    Exchange::query()->create(['name' => 'Bitso', 'class' => 'bitso', 'config' => '{}']);

    $resolver = new class extends ExchangeMarketRules
    {
        protected function ccxtMarkets(string $exchange): array
        {
            return ['ATOM/USD' => [
                'spot' => true, 'active' => true,
                'limits' => ['amount' => ['min' => null], 'cost' => ['min' => '10']],
                'precision' => ['amount' => '0.01', 'price' => '0.01'],
            ]];
        }
    };
    $resolver->resolve('bitso', 'ATOM/USD');
    Notification::assertNothingSent();
    $this->assertDatabaseCount('exchange_market_rule_fallbacks', 1);
});

it('does not let a notification delivery failure interfere with safe fallback resolution', function () {
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->getKey(), 'operations.owner_uuids' => []]);
    Exchange::query()->create(['name' => 'Bitso', 'class' => 'bitso', 'config' => '{}']);
    Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('queue unavailable'));

    $resolver = new class extends ExchangeMarketRules
    {
        protected function ccxtMarkets(string $exchange): array
        {
            return ['ATOM/USD' => [
                'spot' => true, 'active' => true,
                'limits' => ['amount' => ['min' => null], 'cost' => ['min' => '10']],
                'precision' => ['amount' => '0.01', 'price' => '0.01'],
            ]];
        }
    };
    expect($resolver->resolve('bitso', 'ATOM/USD')['rules']['amount_min']['source'])->toBe('pending_admin');
    $this->assertDatabaseCount('exchange_market_rule_fallbacks', 1);
});
