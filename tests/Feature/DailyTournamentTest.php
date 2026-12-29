<?php

use App\Domain\Intelligence\DailyTournamentWindows;
use App\Domain\Intelligence\DistributedTournament;
use App\Domain\Intelligence\FairResearchTournament;
use App\Domain\Intelligence\FairShadowPaper;
use App\Domain\Intelligence\FairShadowSession;
use App\Domain\Intelligence\FairTournamentMetrics;
use App\Domain\Intelligence\FairTournamentRanking;
use App\Domain\Intelligence\OwnerTournamentReport;
use App\Domain\Intelligence\ResearchAlgorithmParameters;
use App\Domain\Intelligence\TournamentBalanceComparison;
use App\Domain\Intelligence\TournamentComparison;
use App\Domain\Research\DatasetStore;
use App\Jobs\EvaluateTournamentStep;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\IntelligenceFixtures;

beforeEach(function () {
    $root = sys_get_temp_dir().'/trademinator-daily-'.Str::uuid7();
    config(['research.path' => $root.'/research', 'intelligence.path' => $root.'/models', 'archive.root' => $root.'/archive',
        'queue.default' => 'database', 'intelligence.tournament.connection' => 'database']);
    Queue::fake();
    $this->travelTo('2024-09-01 04:05:00 UTC');
});

afterEach(function () {
    File::deleteDirectory(dirname(config('research.path')));
});

function dailyTournamentSource(): string
{
    $source = IntelligenceFixtures::snapshot(period: '1d', symbol: 'BTC/CAD', exchange: 'ndax');
    $dir = app(DatasetStore::class)->directory($source['dataset_id']);
    $rows = array_map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($dir.'/rows.jsonl'));
    IntelligenceFixtures::balanceMarket($rows, ['precision' => ['quote' => 1e-8], 'limits' => ['cost' => ['min' => null]]], 'ndax', 'BTC/CAD');
    foreach ($rows as $i => &$row) {
        $row['action_label_available_at_ms'] = $row['label_available_at_ms'];
        if ($i >= 212 && ($i % 2 === 0 || $i === 239)) {
            $row['action_label'] = null;
            $row['action_label_available_at_ms'] = null;
        }
        if ($i >= 212 && $i % 5 === 0) {
            $row['vector'][0] = [0.20, 0.22, 0.73][$i % 3];
        }
    }
    unset($row);
    $bytes = implode('', array_map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR)."\n", $rows));
    $source['rows_sha256'] = hash('sha256', $bytes);
    $source['action_label_analysis'] = ['taker_fee' => 0.002, 'history_policy' => 'all_available_eligible_history', 'formula' => 'H=round(sum(d*freq)/sum(freq))'];
    file_put_contents($dir.'/rows.jsonl', $bytes);
    file_put_contents($dir.'/manifest.json', json_encode($source, JSON_THROW_ON_ERROR));
    DB::table('research_datasets')->where('dataset_id', $source['dataset_id'])->update(['manifest' => json_encode($source, JSON_THROW_ON_ERROR)]);

    return $source['dataset_id'];
}

it('trains from the full past, purges delayed labels and charges only the final 30 days including unlabeled decisions', function () {
    $service = app(TournamentComparison::class);
    $dataset = dailyTournamentSource();
    $cohort = $service->load($service->freeze($dataset));
    $action = $cohort['targets']['action'];
    $start = $cohort['history_from_ms'];
    $span = 30 * 86400000;
    expect($cohort['version'])->toBe(DailyTournamentWindows::VERSION)
        ->and($cohort['history_as_of_ms'])->toBe($start + $span)
        ->and($action['folds'])->toHaveCount(3)
        ->and($action['holdout']['test'])->toHaveCount(13)
        ->and($action['legacy_action_times'])->toBe(0);
    foreach ($cohort['targets'] as $task) {
        foreach ([...$task['folds'], $task['holdout']] as $i => $split) {
            $windowStart = $start - ($span * (3 - $i));
            $test = TournamentComparison::materialize($cohort['rows'], $split['test']);
            $train = TournamentComparison::materialize($cohort['rows'], $split['train']);
            expect($split['window_from_ms'])->toBe($windowStart)
                ->and($split['window_until_ms'])->toBe($windowStart + $span)
                ->and(min(array_column($test, 'decision_at_ms')))->toBeGreaterThanOrEqual($windowStart)
                ->and(max(array_column($test, $task['label_time_key'])))->toBeLessThan($windowStart + $span)
                ->and(max(array_column($train, $task['label_time_key'])))->toBeLessThan($windowStart)
                ->and($train[0]['source_index'])->toBe(0)
                ->and($split['purged_rows'])->toBeGreaterThan(0);
        }
    }

    $check = app(TournamentBalanceComparison::class)->preflight($cohort, true);
    $balance = $check['balance'];
    $windows = $balance['windows'];
    expect(array_keys($windows))->toBe([$action['holdout']['split_sha256']]);
    $frames = reset($windows);
    expect($frames)->toHaveCount(28)
        ->and($frames[0]['decision_at_ms'])->toBe($start)
        ->and(end($frames)['at'])->toBeLessThan($cohort['history_as_of_ms'])
        ->and($cohort['rows'][0]['action'])->toBeNull()
        ->and($cohort['rows'][27]['action'])->toBeNull()
        ->and($balance['rules']['assumptions'][0])->toContain('BTC at each limit price')
        ->and(FairShadowPaper::policy($balance, 'BTC/CAD', '5')['rules'])->toBe($balance['rules']);
    $this->assertDatabaseEmpty('intelligence_tournament_runs');
    Queue::assertNothingPushed();
});

it('runs a frozen daily comparison through the distributed queue and displays its single profit window', function () {
    $dataset = dailyTournamentSource();
    $jobs = app(DistributedTournament::class);
    $preview = $jobs->requestEligible($dataset, 2400, true);
    expect($preview)->not->toHaveKey('reason');
    $this->assertDatabaseEmpty('tournament_comparison_cohorts');
    $run = $jobs->requestEligible($dataset, 2400, false)['run_id'];
    $offset = 0;
    for ($tick = 0; $tick < 20; $tick++) {
        $jobs->dispatch();
        $messages = Queue::pushed(EvaluateTournamentStep::class)->all();
        foreach (array_slice($messages, $offset) as $job) {
            $job->handle($jobs);
        }
        $offset = count($messages);
        if ($jobs->progress($run)['phase'] === 'completed') {
            break;
        }
    }
    $detail = app(OwnerTournamentReport::class)->readRun($run);
    expect($detail['row']->status)->toBe('completed')
        ->and($detail['manifest']['selection_policy'])->toBe(DailyTournamentWindows::SELECTION);
    $task = $detail['report']['tasks']['action'];
    expect($task['complete_evaluation'])->toBeTrue()->and($task['profit_rank'])->toHaveCount(4);
    foreach ($task['candidates'] as $candidate) {
        expect($candidate['validation'])->not->toHaveKey('balance')
            ->and($candidate['holdout']['balance']['decisions'])->toBe(28)
            ->and($candidate['holdout']['balance']['windows'])->toHaveCount(1)
            ->and($candidate['holdout']['evaluated'])->toBe(13);
    }
    $verified = app(FairShadowSession::class)->verifiedSource($run, 'action');
    expect($task['validation_leader'])->toBe('decision_tree')
        ->and($task['research_leader'])->toBe('weighted_knn')
        ->and($verified['leader'])->toBe($task['research_leader'])
        ->and($verified['pointer']['sha256'])->toBe($task['candidates']['weighted_knn']['holdout']['evaluated_fit']['sha256']);
    $this->assertDatabaseCount('tournament_evaluated_fits', 8);
    $this->assertDatabaseEmpty('intelligence_heads');
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->user_id]);
    $this->actingAs($owner)->get('/owner/tournaments/'.$run)->assertOk()->assertSee('30-day profit ranking')
        ->assertSee('BTC at each limit price')->assertDontSee('Each learner carries one balance through the validation periods');
    $this->get('/owner/tournaments/categories/market-action')->assertOk()->assertSee('30-day profit');
})->skip(fn () => extension_loaded('tensor'), 'Native tensor deterministic fitting is not qualified.');

it('locks daily settings before comparing profit and never substitutes a runner-up on failed confirmation', function () {
    $s = ['split_sha256' => 'score'];
    $cohort = ['version' => DailyTournamentWindows::VERSION, 'targets' => ['action' => ['holdout' => $s]]];
    $points = [];
    foreach (range(1, 20) as $i) {
        $points[] = FairTournamentMetrics::observation(['decision_at_ms' => $i, 'action' => 'buy'], 'action', TournamentComparison::TARGETS['action'], ['buy' => 1.0], 0.6);
    }
    $metrics = FairTournamentMetrics::summarize($points, 'action', TournamentComparison::TARGETS['action']);
    $entries = [];
    foreach (['precise', 'profitable'] as $name) {
        $entries[$name] = ['selected_variant' => 'locked', 'validation' => ['validation_eligible' => true, 'complete' => true]];
    }
    $selection = ['complete_search' => true, 'validation_leader' => 'precise', 'validation_rank' => array_keys($entries), 'candidates' => $entries];
    $frames = [];
    foreach (['10', '11', '14'] as $i => $price) {
        $frames[] = ['at' => $i + 1, 'open' => $price, 'close' => $price, 'high' => $price, 'low' => $price, 'volume' => '1000', 'buy_limit' => '100', 'delta' => '0'];
    }
    $t = ResearchAlgorithmParameters::relativeThresholds('action') + ['profit_window' => DailyTournamentWindows::SELECTION,
        'balance' => ['status' => 'ready', 'windows' => ['score' => $frames], 'rules' => ['fee_side' => 'get', 'fee' => '0', 'risk_factor' => '0.25', 'amount_step' => '1', 'tick_size' => '1', 'min_cost' => '1', 'min_price' => '0', 'min_amount' => '1']]];
    $run = function (string $actions, bool $fail = false) use ($cohort, $selection, $metrics, $t, $s) {
        return app(FairResearchTournament::class)->finishTarget($cohort, 'action', $selection, $t,
            function ($name, $variant) use ($metrics, $actions, $fail, $s) {
                expect($variant)->toBe('locked');
                $result = $metrics + $s + ['balance_actions' => $name === 'precise' ? 'BSH' : $actions];
                if ($name === 'profitable' && $fail) {
                    $result['coverage'] = 0.0;
                }

                return $result;
            }, fn () => ['status' => 'unavailable']);
    };
    $winner = $run('BHS');
    $policy = ['comparison_version' => DailyTournamentWindows::VERSION, 'selection_policy' => DailyTournamentWindows::SELECTION, 'thresholds' => ['action' => $t]];
    expect($winner['validation_leader'])->toBe('precise')
        ->and($winner['research_leader'])->toBe('profitable')
        ->and(FairTournamentRanking::selectedLeader($winner, 'action', $policy))->toBe('profitable')
        ->and($run('BHS', true)['research_leader'])->toBeNull()
        ->and($run('BSH')['research_leader'])->toBeNull()
        ->and($run('BSH')['balance_tie'])->toHaveCount(2);
    $winner['profit_leader'] = 'precise';
    expect(fn () => FairTournamentRanking::selectedLeader($winner, 'action', $policy))->toThrow(RuntimeException::class);
});
