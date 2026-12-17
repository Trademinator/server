<?php

use App\Domain\Intelligence\FairTournamentRanking;
use App\Domain\Intelligence\TournamentBalanceComparison;
use App\Domain\Intelligence\TournamentBalanceReplay;
use App\Domain\Intelligence\TournamentProfit;

function simulateActionBalances(string $actions, array $prices, array $rules = [], array $overrides = []): array
{
    $windows = [];
    foreach ($prices as $i => $price) {
        $windows[] = ($overrides[$i] ?? []) + ['at' => 100 + $i, 'open' => (string) $price, 'close' => (string) $price,
            'low' => (string) $price, 'high' => (string) $price, 'volume' => '10000', 'buy_limit' => '1000', 'delta' => '0'];
    }

    return TournamentBalanceReplay::run(['status' => 'ready', 'version' => TournamentBalanceComparison::VERSION,
        'profit' => TournamentProfit::identity(), 'base_asset' => 'XRP', 'quote_asset' => 'USD',
        'minimum_profit' => '0', 'rules' => $rules + [
            'fee' => '0', 'fee_side' => 'get', 'tick_size' => '1', 'amount_step' => '1', 'min_amount' => '1', 'min_cost' => '1', 'min_price' => '0', 'risk_factor' => '0.25',
        ], 'windows' => ['split' => $windows]], [['split_sha256' => 'split', 'status' => 'evaluated', 'balance_actions' => $actions]]);
}

it('counts only the realized portion of completed sales and leaves open inventory untouched', function () {
    $account = simulateActionBalances('BBS-HBSS', [10, 8, 8, 7, 7, 9, 10, 10]);
    expect($account['buys'])->toBe(3)
        ->and($account['sells'])->toBe(1)
        ->and(bccomp($account['quote'], '811', 24))->toBe(0)
        ->and(bccomp($account['base'], '25', 24))->toBe(0)
        ->and(bccomp($account['realized_profit'], '61', 24))->toBe(0);
    $open = simulateActionBalances('BH', [10, 2]);
    expect(bccomp($open['realized_profit'], '0', 24))->toBe(0)
        ->and(bccomp($open['net_profit'], '-200', 24))->toBe(0)
        ->and(bccomp($open['base'], '25', 24))->toBe(0);
});

it('blocks sales at break-even after fees and applies both fees to the cost of partial sales', function () {
    $fee = ['fee' => '0.01'];
    $account = simulateActionBalances('BSS', [10, 10, 11], $fee);
    expect($account['sells'])->toBe(1)
        ->and(bccomp($account['base'], '0.75', 24))->toBe(0)
        ->and(bccomp($account['quote'], '1011.36', 24))->toBe(0)
        ->and(bccomp($account['realized_profit'], bcsub('261.36', bcdiv('6000', '24.75', 24), 24), 24))->toBe(0);
    $blocked = simulateActionBalances('BS', [99, 101], $fee + ['fee_side' => 'quote']);
    expect($blocked['sells'])->toBe(0);
});

it('requires price improvement and cannot skip an unprofitable newer purchase', function () {
    $account = simulateActionBalances('BBBS', [10, 10, 11, 10]);
    expect($account['buys'])->toBe(1)->and($account['sells'])->toBe(0);
    $blocked = simulateActionBalances('BSBS', [10, 20, 30, 25], ['max_cost' => '250']);
    expect($blocked['sells'])->toBe(1)->and($blocked['buys'])->toBe(2);
    $mixed = simulateActionBalances('BBBSS', [10, 6, 7, 7, 8]);
    expect($mixed['buys'])->toBe(3)->and($mixed['sells'])->toBe(1)
        ->and(bccomp($mixed['base'], '25', 24))->toBe(0);
});

it('shares risk and candle liquidity across main and backup and respects minimums', function () {
    $input = [0 => ['delta' => '-2', 'low' => '8', 'buy_limit' => '20', 'volume' => '40']];
    $account = simulateActionBalances('B', [10], [], $input);
    expect($account['buys'])->toBe(2)->and($account['backup_fills'])->toBe(1)
        ->and(bccomp($account['base'], '40', 24))->toBe(0)
        ->and(bccomp($account['quote'], '640', 24))->toBe(0);
    $input[0]['volume'] = '39';
    expect(simulateActionBalances('B', [10], [], $input)['buys'])->toBe(1)
        ->and(simulateActionBalances('B', [10], ['min_cost' => '210'], $input)['buys'])->toBe(0)
        ->and(simulateActionBalances('B', [10], [], [['volume' => '0']])['buys'])->toBe(0)
        ->and(simulateActionBalances('S', [10])['sells'])->toBe(0)
        ->and(simulateActionBalances('BS', [10])['status'])->toBe('unavailable');
});

it('enforces the Crypto.com USD effective notional on the rounded order while charging the actual price', function () {
    $limits = ['tick_size' => '0.0001', 'amount_step' => '0.0001', 'min_amount' => '0.0001', 'min_cost' => '1'];
    $crypto = ['minimum_policy' => TournamentBalanceComparison::CRYPTOCOM_USD] + $limits;
    $one = [['buy_limit' => '1']];
    // Slippage puts the limit above USD 1, but one unit at the opening trade falls short.
    expect(simulateActionBalances('B', ['0.9998'], $limits, $one)['buys'])->toBe(1)
        ->and(simulateActionBalances('B', ['0.9998'], $crypto, $one)['buys'])->toBe(0);
    $accepted = simulateActionBalances('B', ['1'], $crypto, $one);
    expect($accepted['buys'])->toBe(1)->and(bccomp($accepted['quote'], '998.9995', 24))->toBe(0);
    // The lower Backup price is below the minimum even though the opening price qualifies.
    $backup = simulateActionBalances('B', ['1'], $crypto, [['buy_limit' => '1', 'delta' => '-0.1', 'low' => '0.8']]);
    expect($backup['buys'])->toBe(1)->and($backup['backup_fills'])->toBe(0);
    expect(simulateActionBalances('B', ['2000'], $crypto, [['buy_limit' => '0.0004999']])['buys'])->toBe(0)
        ->and(simulateActionBalances('B', ['2000'], $crypto, [['buy_limit' => '0.0005']])['buys'])->toBe(1);
});

it('derives the NDAX CAD minimum and rounds upward to the currency step at each BUY or SELL limit', function (string $minimumPolicy) {
    $r = ['minimum_policy' => $minimumPolicy, 'tick_size' => '0.01', 'amount_step' => '0.000001', 'quote_step' => '0.00000001',
        'min_amount' => '0.01', 'min_cost' => null, 'fee_side' => 'quote', 'fee' => '0.002'];
    $one = [['buy_limit' => '0.01']];
    expect(simulateActionBalances('B', [10], $r, [['buy_limit' => '0.009999']])['buys'])->toBe(0)
        ->and(simulateActionBalances('B', [10], $r, $one)['buys'])->toBe(1)
        ->and(simulateActionBalances('B', [10], ['min_amount' => '0'] + $r, $one)['buys'])->toBe(0)
        ->and(simulateActionBalances('B', [10], ['quote_step' => null] + $r, $one)['buys'])->toBe(0)
        ->and(simulateActionBalances('B', [10], ['min_cost' => '1'] + $r, $one)['buys'])->toBe(0)
        ->and(simulateActionBalances('B', [10], ['minimum_policy' => 'unknown'] + $r, $one)['buys'])->toBe(0);
    expect(simulateActionBalances('BS', [10, 11], $r, $one)['sells'])->toBe(1);
    // After slippage and tick rounding, 123.45 * 0.01 = 1.23450000 CAD.
    $accepted = simulateActionBalances('B', ['123.39'], $r, $one);
    expect(bccomp($accepted['base'], '0.01', 24))->toBe(0)
        ->and(bccomp($accepted['fees_quote'], '0.002469', 24))->toBe(0);
    $cent = ['quote_step' => '0.01'] + $r;
    // A hypothetical cent currency step would require at least 1.24 CAD.
    expect(simulateActionBalances('B', ['123.39'], $cent, [['buy_limit' => '0.010044']])['buys'])->toBe(0)
        ->and(simulateActionBalances('B', ['123.39'], $cent, [['buy_limit' => '0.010045']])['buys'])->toBe(1)
        ->and(simulateActionBalances('B', ['99.96'], $cent, $one)['buys'])->toBe(1);
})->with([TournamentBalanceComparison::NDAX_DERIVED_CAD, TournamentBalanceComparison::NDAX_BASE_AT_LIMIT]);

it('uses profit before base even below display precision and never ranks by free cash or marked value', function () {
    $entry = fn (string $gain, string $coins, bool $eligible, float $quality) => ['validation' => [
        'validation_eligible' => $eligible, 'walk_forward_mean' => $quality,
        'balance' => ['status' => 'evaluated', 'realized_profit' => $gain, 'base' => $coins, 'quote' => $quality * 1000, 'equity' => $quality * 2000],
    ]];
    $entries = ['poor' => $entry('999', '99', false, 0.9), 'high_precision' => $entry('1.20', '2', true, 0.99),
        'exact_tie_more_xrp' => $entry('1.200', '3', true, 0.71), 'best' => $entry('1.200000000000000000000001', '0', true, 0.65)];
    expect(array_keys(FairTournamentRanking::order($entries)))->toBe(['best', 'exact_tie_more_xrp', 'high_precision', 'poor']);
    $left = $entries['best']['validation']['balance'];
    expect(TournamentBalanceReplay::compare($left, array_replace($left, ['quote' => '1', 'equity' => '1'])))->toBe(0);
});
