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

it('keeps NDAX unknown until explicit review and honors newly published costs', function () {
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->getKey()]);
    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()]);
    Notification::fake();
    Exchange::query()->create(['name' => 'Ndax', 'class' => 'ndax', 'config' => '{}']);
    $resolver = new class extends ExchangeMarketRules
    {
        public ?string $cost = null;

        protected function ccxtMarkets(string $exchange): array
        {
            return ['BTC/CAD' => ['spot' => true, 'active' => true, 'limits' => ['amount' => ['min' => '0.00001'], 'cost' => ['min' => $this->cost]], 'precision' => ['amount' => '0.00000001', 'price' => '0.01']]];
        }
    };
    $read = fn () => $resolver->resolve('ndax', 'BTC/CAD');
    expect($read())->toMatchArray(['minimum_cost_condition' => 'unknown', 'complete' => false]);
    $id = DB::table('exchange_market_rule_fallbacks')->sole()->id;
    $url = route('owner.market-rule-fallbacks.update', $id);
    $dashboard = route('owner.market-rule-fallbacks');
    $this->get($dashboard)->assertOk()->assertSeeText('Quantity only (confirmed)')->assertViewHas('pending', 1);
    $source = 'https://ndax.io/test-evidence';
    $this->put($url, ['condition' => 'fixed', 'value' => '1.25', 'source_url' => $source])->assertSessionHasNoErrors()->assertRedirect($dashboard);
    expect($read()['rules']['cost_min']['value'])->toBe('1.25');
    $this->put($url, ['condition' => 'quantity_only', 'value' => '', 'source_url' => $source])->assertSessionHasNoErrors();
    $confirmed = $read();
    expect($confirmed)->toMatchArray(['minimum_cost_condition' => 'quantity_only', 'complete' => true])
        ->and($confirmed['rules']['cost_min'])->toMatchArray(['source' => 'server_fallback', 'value' => null, 'source_url' => $source]);
    $this->get($dashboard)->assertViewHas('pending', 0);
    $resolver->cost = '10';
    expect($read()['minimum_cost_condition'])->toBe('fixed')->and($read()['rules']['cost_min']['source'])->toBe('ccxt');
    $resolver->cost = null;
    $this->put($url, ['condition' => 'unknown', 'value' => '', 'source_url' => ''])->assertSessionHasNoErrors();
    expect($read())->toMatchArray(['minimum_cost_condition' => 'unknown', 'complete' => false]);
});

it('rejects invalid or contradictory cost reviews without changing a pending row', function () {
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->getKey()]);
    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()]);
    $table = DB::table('exchange_market_rule_fallbacks');
    $id = $table->insertGetId(['exchange' => 'ndax', 'rule' => 'cost_min', 'symbol' => 'ETH/CAD']);
    $url = route('owner.market-rule-fallbacks.update', $id);
    foreach ([['fixed', '0'], ['fixed', ''], ['fixed', '1e1'], ['fixed', '-1'], ['unknown', '2'], ['quantity_only', '1']] as [$condition,$value]) {
        $this->put($url, compact('condition', 'value') + ['source_url' => 'https://ndax.io/test'])->assertSessionHasErrors('value');
    }
    foreach (['', 'http://ndax.io', 'https://ndax.io.example.org'] as $source) {
        $this->put($url, ['condition' => 'quantity_only', 'source_url' => $source])->assertSessionHasErrors('source_url');
    }
    $this->assertDatabaseHas('exchange_market_rule_fallbacks', ['id' => $id, 'quantity_only' => false, 'reviewed_at' => null, 'value' => null]);
    $this->actingAs(User::factory()->create())->put($url, ['condition' => 'quantity_only', 'source_url' => 'https://ndax.io/test'])->assertForbidden();
});
