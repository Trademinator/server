<?php

use App\Domain\Client\PaperExecutionModel;
use App\Domain\Intelligence\FairShadowPaper;
use App\Domain\Intelligence\FairTournamentRanking;
use App\Domain\Intelligence\TournamentBalanceComparison;
use App\Domain\Intelligence\TournamentBalanceReplay;
use App\Domain\Intelligence\TournamentProfit;
use Composer\InstalledVersions;
use Trademinator\Profit\Exception\InvalidInput;

function profitReplayPolicy(array $prices = ['1', '1.35', '1.51', '1.53', '2.01'], array $rules = []): array
{
    $frames = [];
    foreach ($prices as $index => $price) {
        $frames[] = ['at' => 1700000000000 + 60000 * $index, 'open' => $price, 'close' => $price,
            'low' => $price, 'high' => $price, 'volume' => '1000', 'buy_limit' => '1000', 'delta' => '0'];
    }

    return ['status' => 'ready', 'version' => TournamentBalanceComparison::VERSION, 'profit' => TournamentProfit::identity(),
        'initial_quote' => '1000', 'base_asset' => 'XRP', 'quote_asset' => 'USD', 'policy' => 'two_order',
        'minimum_profit' => '0', 'slippage_bps' => '5', 'volume_participation' => '0.01',
        'rules' => $rules + ['fee' => '0.01', 'fee_side' => 'get', 'tick_size' => '0.01', 'amount_step' => '0.01',
            'min_amount' => '0.01', 'min_cost' => '0', 'min_price' => '0', 'risk_factor' => '0.25', 'max_cost' => '3'],
        'windows' => ['test' => $frames]];
}

function profitReplay(array $policy, string $actions): array
{
    return TournamentBalanceReplay::run($policy, [['status' => 'evaluated', 'split_sha256' => 'test', 'balance_actions' => $actions]]);
}

it('eliminates the P0 false winner and conserves the last fraction of acquisition cost', function () {
    $policy = profitReplayPolicy();
    $a = profitReplay($policy, 'BSHHS');
    $b = profitReplay($policy, 'BHSSH');

    expect($a['realized_profit'])->toBe('1.459455000000000000000000');
    expect($b['realized_profit'])->toBe('1.459455000000000000000000');
    expect($a['quote'])->toBe($b['quote'])->toBe('1001.459455000000000000000000');
    expect($a['remaining_lots'])->toBe([]);
    expect($b['remaining_lots'])->toBe([]);
    expect(TournamentBalanceReplay::compare($a, $b))->toBe(0);
    expect(FairShadowPaper::comparison(['incumbent' => $a, 'challenger' => $b]))->toBe(['leader' => null, 'basis' => 'tie']);
    $candidates = [];
    foreach (['a' => $a, 'b' => $b] as $name => $wallet) {
        $candidates[$name] = ['validation' => ['validation_eligible' => true], 'holdout' => ['balance' => $wallet]];
    }
    expect(FairTournamentRanking::dailyProfit($candidates, true))->toBe([
        'profit_rank' => ['a', 'b'], 'profit_leader' => null, 'balance_tie' => ['a', 'b'],
    ]);
});

it('retains exact unallocated cost after a partial sale and records reproducible inputs', function () {
    $policy = profitReplayPolicy(['1', '1.35']);
    $wallet = profitReplay($policy, 'BS');

    expect($wallet['profit']['algorithm'])->toBe('strict-lifo-v2');
    expect($wallet['profit']['package']['reference'])->toBe(InstalledVersions::getReference('trademinator/profit'));
    expect($wallet['remaining_lots'][0])->toMatchArray([
        'acquisition_quantity' => '2.97', 'acquisition_cost' => '3', 'remaining_quantity' => '0.75',
        'remaining_cost' => '0.757575757575757575757576',
        'acquired_at' => '2023-11-14T22:13:20.000000Z',
    ]);
    $inputs = $wallet['profit_inputs'];
    $restored = $inputs['policy'] + ['status' => 'ready', 'windows' => ['test' => $inputs['frames']]];
    expect(profitReplay($restored, $inputs['actions']))->toBe($wallet);
});

it('preserves the historical P0 rounding result without labelling it as shared profit', function (string $version) {
    $policy = profitReplayPolicy();
    $policy['version'] = $version;
    unset($policy['profit']);
    $a = profitReplay($policy, 'BSHHS');
    $b = profitReplay($policy, 'BHSSH');

    expect($a['realized_profit'])->toBe('1.459455000000000000000001');
    expect($b['realized_profit'])->toBe('1.459455000000000000000000');
    expect($a)->not->toHaveKey('profit')->not->toHaveKey('profit_inputs');
    expect(TournamentBalanceReplay::compare($a, $b))->toBe(1);
    expect(FairShadowPaper::policy($policy, 'XRP/USD', '5')['execution'])->toBe(FairShadowPaper::LEGACY_EXECUTION);
})->with([TournamentBalanceComparison::LEGACY_VERSION, TournamentBalanceComparison::PREVIOUS_VERSION]);

it('keeps legacy and shared wallets equal across fee modes, rates and blocked LIFO prefixes', function (string $mode, string $fee, array $buys, string $sell) {
    $prices = [...$buys, $sell];
    $policy = profitReplayPolicy($prices, ['fee_side' => $mode, 'fee' => $fee, 'tick_size' => '1', 'max_cost' => '100']);
    $actions = str_repeat('B', count($buys)).'S';
    $current = profitReplay($policy, $actions);
    $policy['version'] = TournamentBalanceComparison::PREVIOUS_VERSION;
    unset($policy['profit']);
    $legacy = profitReplay($policy, $actions);

    foreach (['quote', 'base', 'fees_quote', 'buys', 'sells', 'backup_fills'] as $field) {
        expect($current[$field])->toBe($legacy[$field]);
    }
})->with(function () {
    foreach (['base', 'quote', 'get', 'give'] as $mode) {
        foreach (['0', '0.01', '0.025'] as $fee) {
            foreach ([['10'], ['12', '10'], ['14', '11', '9']] as $buys) {
                foreach (range(9, 15) as $sell) {
                    yield $mode.' '.$fee.' '.implode('/', $buys).' -> '.$sell => [$mode, $fee, $buys, (string) $sell];
                }
            }
        }
    }
});

it('refuses missing, foreign and mixed profit identities before replay', function (string $change) {
    $policy = profitReplayPolicy();
    switch ($change) {
        case 'missing': unset($policy['profit']);
            break;
        case 'v1': $policy['profit']['algorithm'] = 'strict-lifo-v1';
            break;
        case 'algorithm': $policy['profit']['algorithm'] = 'other-lifo';
            break;
        case 'reference': $policy['profit']['package']['reference'] = str_repeat('f', 40);
            break;
        case 'unknown version': $policy['version'] = 'action-client-balances-future';
            break;
        case 'legacy with new stamp': $policy['version'] = TournamentBalanceComparison::PREVIOUS_VERSION;
            break;
    }

    expect(fn () => profitReplay($policy, 'BSHHS'))->toThrow(RuntimeException::class);
    expect(fn () => FairShadowPaper::policy($policy, 'XRP/USD', '5'))->toThrow(RuntimeException::class);
})->with(['missing', 'v1', 'algorithm', 'reference', 'unknown version', 'legacy with new stamp']);

it('rejects mixed cohorts even when the incompatible candidate is ineligible', function (string $change) {
    $policy = profitReplayPolicy();
    $a = profitReplay($policy, 'BSHHS');
    $b = $a;
    switch ($change) {
        case 'legacy': unset($b['profit']);
            break;
        case 'algorithm': $b['profit']['algorithm'] = 'other-lifo';
            break;
        case 'reference': $b['profit']['package']['reference'] = str_repeat('f', 40);
            break;
        case 'currency': $other = $policy;
            $other['quote_asset'] = 'CAD';
            $b = profitReplay($other, 'BSHHS');
            break;
        case 'window': $other = $policy;
            $other['windows']['test'][0]['at']--;
            $b = profitReplay($other, 'BSHHS');
            break;
    }
    $variants = ['a' => ['validation' => ['validation_eligible' => true, 'balance' => $a]],
        'b' => ['validation' => ['validation_eligible' => false, 'balance' => $b]]];

    expect(fn () => TournamentBalanceReplay::compare($a, $b))->toThrow(RuntimeException::class);
    expect(fn () => FairTournamentRanking::order($variants))->toThrow(RuntimeException::class);
    expect(fn () => FairShadowPaper::comparison(['incumbent' => $a, 'challenger' => $b]))->toThrow(RuntimeException::class);
})->with(['legacy', 'algorithm', 'reference', 'currency', 'window']);

it('does not accept an old worker result under a shared-engine manifest', function () {
    $policy = profitReplayPolicy();
    $legacy = $policy;
    $legacy['version'] = TournamentBalanceComparison::PREVIOUS_VERSION;
    unset($legacy['profit']);
    $old = profitReplay($legacy, 'BSHHS');

    expect(fn () => TournamentBalanceReplay::run($policy, [[
        'status' => 'evaluated', 'split_sha256' => 'test', 'balance_actions' => 'BSHHS', 'balance' => $old,
    ]]))->toThrow(RuntimeException::class, 'frozen profit contract');
});

it('refuses a shadow whose execution version disagrees with its profit policy', function () {
    $policy = FairShadowPaper::policy(profitReplayPolicy(), 'XRP/USD', '5');
    $policy['execution'] = FairShadowPaper::LEGACY_EXECUTION;
    $paper = new FairShadowPaper(new PaperExecutionModel);

    expect(fn () => $paper->replay([], [], $policy))->toThrow(RuntimeException::class, 'algorithm differ');
});

it('uses the remaining lot cost for a Backup sale after Main consumes part of it', function () {
    $policy = profitReplayPolicy(['1', '1.35']);
    $policy['windows']['test'][1]['delta'] = '0.66';
    $policy['windows']['test'][1]['high'] = '2.01';

    $wallet = profitReplay($policy, 'BS');

    expect($wallet['sells'])->toBe(2);
    expect($wallet['backup_fills'])->toBe(1);
    expect($wallet['remaining_lots'])->toBe([]);
    expect($wallet['realized_profit'])->toBe('1.459455000000000000000000');
});

it('leaves inventory intact when quantized proceeds remove an apparently positive margin', function () {
    $tiny = '0.000000000000000000000001';
    $policy = profitReplayPolicy(['1', '1.5'], [
        'fee' => '0', 'amount_step' => $tiny, 'min_amount' => $tiny, 'max_amount' => $tiny,
    ]);

    $wallet = profitReplay($policy, 'BS');

    expect($wallet['buys'])->toBe(1);
    expect($wallet['sells'])->toBe(0);
    expect($wallet['realized_profit'])->toBe('0');
    expect($wallet['remaining_lots'][0]['remaining_cost'])->toBe($tiny);
    expect($wallet['base'])->toBe($tiny);
    expect($wallet['profit_stops'][0]['reason'])->toBe('quantized_margin_not_met');
});

it('retains the blocking lot identity when a sale fails strict profitability', function () {
    $policy = profitReplayPolicy(['1', '1']);

    $wallet = profitReplay($policy, 'BS');

    expect($wallet['sells'])->toBe(0);
    expect($wallet['profit_stops'][0]['reason'])->toBe('not_strictly_profitable');
    expect($wallet['profit_stops'][0]['lot_id'])->toBe($wallet['remaining_lots'][0]['lot_id']);
});

it('replays a pre-P4 paired shadow with its original rounding and comparison', function () {
    $balance = profitReplayPolicy();
    $balance['version'] = TournamentBalanceComparison::PREVIOUS_VERSION;
    unset($balance['profit']);
    $policy = FairShadowPaper::policy($balance, 'XRP/USD', '5');
    $points = $bars = [];
    $codes = ['incumbent' => 'BSHHS', 'challenger' => 'BHSSH'];
    foreach ($balance['windows']['test'] as $index => $bar) {
        $decision = $bar['at'] - 60000;
        $bars[$decision] = $bar + ['decision_at_ms' => $decision, 'fill_open_ms' => $bar['at']];
        $actions = [];
        foreach ($codes as $arm => $code) {
            $actions[$arm] = ['B' => 'buy', 'S' => 'sell', 'H' => 'hodl'][$code[$index]];
        }
        $points[$decision] = ['status' => 'paired', 'fill_open_ms' => $bar['at'], 'paper_actions' => $actions];
    }

    $paper = (new FairShadowPaper(new PaperExecutionModel))->replay($points, $bars, $policy);

    expect($paper['basis'])->toBe(FairShadowPaper::LEGACY_EXECUTION);
    expect($paper['accounts']['incumbent']['realized_profit'])->toBe('1.459455000000000000000001');
    expect($paper['accounts']['challenger']['realized_profit'])->toBe('1.459455000000000000000000');
    expect($paper['accounts']['incumbent'])->not->toHaveKey('profit');
    expect(FairShadowPaper::comparison($paper['accounts']))->toBe(['leader' => 'incumbent', 'basis' => 'realized_profit']);
});

it('uses numeric equal-time ordering through the installed v2 adapter', function () {
    $lots = [];
    foreach (['9' => '999', '10' => '888'] as $key => $cost) {
        $lots[] = ['lot_id' => 'purchase-'.$key, 'scope_id' => 'test', 'base_currency' => 'BTC', 'quote_currency' => 'CAD',
            'acquired_at' => '2026-01-01T00:00:00.000000Z', 'lifo_key' => (string) $key, 'basis_id' => 'purchase-'.$key,
            'acquisition_quantity' => '1', 'acquisition_cost' => $cost, 'remaining_quantity' => '1', 'remaining_cost' => $cost];
    }
    $inventory = ['scope_id' => 'test', 'base_currency' => 'BTC', 'quote_currency' => 'CAD', 'lots' => $lots];
    $calculator = TournamentProfit::calculator();
    $sale = $calculator->syntheticSale($inventory + ['sold_base' => '1', 'price' => '950',
        'fee_rate' => '0', 'fee_mode' => 'quote', 'minimum_profit' => '0']);

    expect($sale['algorithm'])->toBe('strict-lifo-v2');
    expect($sale['filled'])->toBeTrue();
    expect($sale['sale']['realized_profit'])->toBe('62');
    expect($sale['sale']['matches'][0]['lot_id'])->toBe('purchase-10');
    expect($sale['remaining_lots'][0]['lifo_key'])->toBe('9');

    $inventory['lots'][1]['lifo_key'] = 'text:10';
    expect(fn () => $calculator->orderedLots($inventory))->toThrow(InvalidInput::class);
    $inventory['lots'] = $lots;
    $inventory['lots'][0]['remaining_cost'] = str_repeat('9', 65);
    expect(fn () => $calculator->orderedLots($inventory))->toThrow(InvalidInput::class);
});
