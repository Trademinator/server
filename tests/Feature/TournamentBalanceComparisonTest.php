<?php

use App\Domain\Client\RiskFactorCalculator;
use App\Domain\Intelligence\FairResearchTournament;
use App\Domain\Intelligence\FairTournamentMetrics;
use App\Domain\Intelligence\ResearchAlgorithmParameters;
use App\Domain\Intelligence\TournamentBalanceComparison;
use App\Domain\Intelligence\TournamentBalanceReplay;
use App\Domain\Intelligence\TournamentComparison;
use App\Domain\Intelligence\TournamentProfit;
use App\Domain\MarketData\CandleTimeframe;
use App\Domain\MarketData\MarketCatalog;
use App\Repositories\ExchangeRepository;
use App\Repositories\TickerRepository;
use ccxt\bitso;
use ccxt\ndax;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\IntelligenceFixtures;

it('uses all sampled decisions without feeding trading outcomes into the learner and keeps the holdout separate', function () {
    $root = sys_get_temp_dir().'/balance-'.Str::uuid7();
    config(['research.path' => $root.'/research', 'intelligence.path' => $root.'/models']);
    $source = IntelligenceFixtures::snapshot();
    try {
        $cohort = app(TournamentComparison::class)->prepare($source['dataset_id'], 240);
        IntelligenceFixtures::balanceMarket($cohort['rows']);
        $split = $cohort['targets']['action']['folds'][0];
        $unlabelled = $split['test'][3];
        $cohort['rows'][$unlabelled]['action'] = null;
        array_splice($split['test'], 3, 1);
        $cohort['targets']['action']['folds'][0] = $split;
        $fair = app(FairResearchTournament::class);
        $manifest = $fair->manifest(str_repeat('a', 64), $cohort, 90, 'inline_test');
        $thresholds = $manifest['thresholds']['action'];
        $policy = $thresholds['balance'];
        expect($policy['status'])->toBe('ready')->and($policy['initial_quote'])->toBe('1000')
            ->and($policy['rules']['risk_factor'])->toBe('0.2500000000000000');
        $plans = $manifest['candidates']['action']['weighted_knn'];
        $variant = array_key_first($plans);
        $result = $fair->evaluateSplit($cohort['rows'], 'action', 'weighted_knn', $variant, $plans[$variant], $split,
            $thresholds, $manifest['runtime'], hrtime(true) + 5000000000, false, true);
        expect($result['status'])->toBe('evaluated')->and($result['evaluated'])->toBe(count($split['test']))
            ->and(strlen($result['balance_actions']))->toBe(count($split['test']) + 1);
        $wallet = TournamentBalanceReplay::run($policy, [$result]);
        expect($wallet['decisions'])->toBe(count($split['test']) + 1);
        unset($policy['windows'][$cohort['targets']['action']['holdout']['split_sha256']]);
        expect(TournamentBalanceReplay::run($policy, [$result]))->toBe($wallet);
    } finally {
        File::deleteDirectory($root);
    }
});

it('does not use future volume to size a buy and refuses missing or future candles', function () {
    $repository = Mockery::mock(TickerRepository::class);
    $repository->shouldReceive('streamHistory')->andReturnUsing(static function (): Generator {
        foreach ([100, 200, 300, 9000] as $i => $volume) {
            yield (1 + $i) * 60000 => ['open' => '10', 'close' => (string) (10 + $i), 'high' => '14', 'low' => '9', 'volume' => (string) $volume];
        }
    });
    $service = new TournamentBalanceComparison(app(MarketCatalog::class), $repository, new CandleTimeframe, new RiskFactorCalculator);
    $cohort = ['exchange' => 'bitso', 'symbol' => 'XRP/USD', 'period' => '1m', 'rows' => [['decision_at_ms' => 180000]]];
    $split = ['test' => [0], 'test_from_ms' => 180000, 'test_until_ms' => 180000];
    $frames = $service->window($cohort, $split, 300000);
    expect($frames[0]['at'])->toBe(240000)
        ->and(bccomp($frames[0]['buy_limit'], '6', 24))->toBe(0)
        ->and(bccomp($frames[0]['delta'], '1', 24))->toBe(0);
    expect(fn () => $service->window($cohort, $split, 299999))->toThrow(RuntimeException::class, 'cutoff');
    $split['test_from_ms'] = 120000;
    expect(fn () => $service->window($cohort, $split, 300000))->toThrow(RuntimeException::class, 'Unverified');
});

it('chooses higher eligible earnings over precision, carries inventory across folds, and leaves identical portfolios tied', function () {
    $classes = TournamentComparison::TARGETS['action'];
    $rows = $folds = $windows = [];
    for ($i = 0; $i < 3; $i++) {
        $rows[] = ['action' => 'buy', 'decision_at_ms' => 100 + $i];
        $key = 'f'.$i;
        $folds[] = ['train' => [0], 'test' => [$i], 'split_sha256' => $key];
        $price = ['10', '15', '20'][$i];
        $windows[$key] = [['at' => 100 + $i, 'open' => $price, 'low' => $price, 'high' => $price, 'close' => $price, 'volume' => '1000', 'buy_limit' => '100', 'delta' => '0']];
    }
    $cohort = ['rows' => $rows, 'targets' => ['action' => ['folds' => $folds, 'target_sha256' => 'a', 'holdout' => ['split_sha256' => 'future'], 'excluded' => [], 'legacy_action_times' => 0]]];
    $plans = ['precise' => ['p' => ['settings' => []]], 'profitable' => ['q' => ['settings' => []]]];
    $policy = ['version' => TournamentBalanceComparison::VERSION, 'profit' => TournamentProfit::identity(),
        'base_asset' => 'XRP', 'quote_asset' => 'USD', 'minimum_profit' => '0',
        'status' => 'ready', 'windows' => $windows, 'rules' => ['fee_side' => 'get', 'fee' => '0', 'risk_factor' => '0.25', 'amount_step' => '1', 'tick_size' => '1', 'min_cost' => '1', 'min_price' => '0', 'min_amount' => '1']];
    $thresholds = ResearchAlgorithmParameters::relativeThresholds('action') + ['balance' => $policy];
    $simulate = function (bool $tie, array $thresholds) use ($cohort, $plans, $classes) {
        $evaluate = function ($algorithm, $variant, $plan, $split) use ($tie, $classes) {
            $points = [];
            for ($i = 0; $i < 20; $i++) {
                $points[] = FairTournamentMetrics::observation(['action' => $algorithm === 'precise' || $i < 18 ? 'buy' : 'sell', 'decision_at_ms' => $i + 1],
                    'action', $classes, ['buy' => 0.95, 'sell' => 0.05], 0.6);
            }
            $actions = $algorithm === 'precise' && ! $tie ? 'BSH' : 'BHS';

            return FairTournamentMetrics::summarize($points, 'action', $classes) + ['split_sha256' => $split['split_sha256'], 'balance_actions' => $actions[(int) substr($split['split_sha256'], 1)]];
        };

        return app(FairResearchTournament::class)->selectTarget($cohort, 'action', $classes, $plans, $thresholds, $evaluate);
    };
    $winner = $simulate(false, $thresholds);
    expect($winner['validation_leader'])->toBe('profitable')
        ->and(bccomp($winner['candidates']['profitable']['validation']['balance']['realized_profit'], '250', 24))->toBe(0);
    $tie = $simulate(true, $thresholds);
    expect($tie['validation_leader'])->toBeNull()->and($tie['balance_tie'])->toHaveCount(2);
    unset($thresholds['balance']['windows']['f1']);
    expect($simulate(false, $thresholds)['validation_leader'])->toBeNull();
});

it('reads the NDAX CAD product increment separately from the instrument price and quantity increments', function () {
    $client = Mockery::mock(ndax::class)->makePartial();
    $client->shouldReceive('describe')->andReturn(['has' => ['spot' => true, 'fetchOHLCV' => true], 'precisionMode' => \ccxt\TICK_SIZE]);
    $client->shouldReceive('fetch_currencies')->once()->andReturn(['CAD' => ['precision' => 1.0e-8], 'SOL' => ['precision' => 0.1]]);
    $client->shouldReceive('fetch_markets')->once()->andReturn([['symbol' => 'SOL/CAD', 'base' => 'SOL', 'quote' => 'CAD', 'spot' => true,
        'precision' => ['price' => 0.01, 'amount' => 0.000001], 'limits' => ['amount' => ['min' => 0.01], 'cost' => ['min' => null]]]]);
    $repo = app(ExchangeRepository::class);
    (new ReflectionProperty($repo, 'ccxtExchange'))->setValue($repo, $client);
    $book = $repo->spotMarkets()['SOL/CAD'];
    expect($book['precision'])->toBe(['price' => 0.01, 'amount' => 0.000001, 'quote' => 1.0e-8])
        ->and($book['limits']['cost']['min'])->toBeNull();
});

it('keeps the Bitso currency step and both fee rates for balance comparisons', function () {
    $client = Mockery::mock(bitso::class)->makePartial();
    $client->shouldReceive('describe')->andReturn(['has' => ['spot' => true, 'fetchOHLCV' => true]]);
    $client->shouldReceive('fetch_currencies')->once()->andReturn(['XRP' => ['precision' => 0.000001]]);
    $client->shouldReceive('fetch_markets')->once()->andReturn([['symbol' => 'XRP/USD', 'base' => 'XRP', 'spot' => true,
        'precision' => ['price' => 0.00001, 'amount' => null], 'maker' => 0.003, 'taker' => 0.0036, 'percentage' => true]]);
    $repo = app(ExchangeRepository::class);
    (new ReflectionProperty($repo, 'ccxtExchange'))->setValue($repo, $client);
    $book = $repo->spotMarkets()['XRP/USD'];
    expect($book['precision']['amount'])->toBe(0.000001)->and($book['maker'])->toBe(0.003)
        ->and($book['taker'])->toBe(0.0036)->and($book['percentage'])->toBeTrue();
});
