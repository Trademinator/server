<?php

use App\Domain\Intelligence\AlgorithmicLabelSets;
use App\Domain\Intelligence\AlgorithmRegistry;
use App\Domain\Intelligence\ComparisonDigest;
use App\Domain\Intelligence\DistributedTournament;
use App\Domain\Intelligence\EvaluatedResearchFit;
use App\Domain\Intelligence\FairResearchTournament;
use App\Domain\Intelligence\FairShadowPaper;
use App\Domain\Intelligence\FairShadowSession;
use App\Domain\Intelligence\FairTournamentMetrics;
use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\TournamentComparison;
use App\Domain\MarketData\MarketPurge;
use App\Domain\Research\DatasetStore;
use App\Jobs\EvaluateTournamentStep;
use App\Jobs\RunFairShadow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\IntelligenceFixtures;

beforeEach(function () {
    $root = sys_get_temp_dir().'/trademinator-fair-shadow-'.Str::uuid7();
    config([
        'research.path' => $root.'/research', 'intelligence.path' => $root.'/models', 'archive.root' => $root.'/archive',
        'queue.default' => 'database', 'intelligence.tournament.connection' => 'database',
        'intelligence.knn.min_train_size' => 36, 'intelligence.knn.test_size' => 12,
        'intelligence.knn.min_validation_rows' => 5, 'intelligence.knn.min_directional_predictions' => 1,
        'intelligence.patterns.enabled' => false, 'intelligence.horizon' => 2, 'intelligence.lookback' => 3,
        'intelligence.min_horizon_distance_observations' => 1, 'lead_lag.enabled' => false,
        'human_training.enabled' => false, 'exchange_fees.taker_overrides.kraken.rate' => 0.002,
    ]);
    Queue::fake();
    $this->travelTo('2024-01-01 04:05:00 UTC');
});

afterEach(function () {
    File::deleteDirectory(dirname(config('research.path')));
});

function fairShadowSource(): array
{
    $source = IntelligenceFixtures::snapshot(240);
    $dir = app(DatasetStore::class)->directory($source['dataset_id']);
    $rows = array_map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($dir.'/rows.jsonl'));
    foreach ($rows as &$row) {
        $row['action_label_available_at_ms'] = $row['label_available_at_ms'];
    }
    unset($row);
    $bytes = implode('', array_map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR)."\n", $rows));
    $source['rows_sha256'] = hash('sha256', $bytes);
    $source['action_label_analysis'] = ['taker_fee' => 0.002, 'history_policy' => 'all_available_eligible_history', 'formula' => 'H=round(sum(d*freq)/sum(freq))'];
    file_put_contents($dir.'/rows.jsonl', $bytes);
    file_put_contents($dir.'/manifest.json', json_encode($source, JSON_THROW_ON_ERROR));
    DB::table('research_datasets')->where('dataset_id', $source['dataset_id'])->update(['manifest' => json_encode($source, JSON_THROW_ON_ERROR)]);

    return $source;
}

function completeFairShadowRun(string $hash): array
{
    $service = app(DistributedTournament::class);
    $id = $service->start($hash);
    $offset = 0;
    for ($tick = 0; $tick < 20; $tick++) {
        $service->dispatch();
        $jobs = Queue::pushed(EvaluateTournamentStep::class)->all();
        foreach (array_slice($jobs, $offset) as $job) {
            $job->handle($service);
        }
        $offset = count($jobs);
        if ($service->progress($id)['phase'] === 'completed') {
            break;
        }
    }
    $row = DB::table('intelligence_tournament_runs')->where('run_id', $id)->first();
    expect($row->status)->toBe('completed');

    return json_decode($row->report, true, flags: JSON_THROW_ON_ERROR);
}

it('preserves evaluated fit bytes and prospectively captures and scores actual paired targets and future paper bars', function () {
    $source = fairShadowSource();
    $model = app(IntelligenceTrainer::class)->train($source['dataset_id']);
    expect($model['status'])->toBe('ready');
    $head = DB::table('intelligence_heads')->first();
    $hash = app(TournamentComparison::class)->freeze($source['dataset_id'], 240);
    $report = completeFairShadowRun($hash);
    $id = $report['run_id'];
    $this->assertDatabaseCount('tournament_evaluated_fits', 8);
    $fits = app(EvaluatedResearchFit::class);
    $cohort = app(TournamentComparison::class)->load($hash);
    foreach ($report['tasks'] as $target => $task) {
        foreach ($task['candidates'] as $name => $candidate) {
            $pointer = $candidate['holdout']['evaluated_fit'];
            $fit = $fits->load($id, $pointer);
            expect($fit['algorithm'])->toBe($name)
                ->and($fit['target'])->toBe($target)
                ->and($fit['variant_id'])->toBe($candidate['selected_variant'])
                ->and($fit['split_sha256'])->toBe($candidate['holdout']['split_sha256'])
                ->and($fit['training_sha256'])->toBe($pointer['training_sha256']);
            $definition = AlgorithmRegistry::current()->research($name, $target);
            $observations = [];
            foreach (array_chunk(TournamentComparison::materialize($cohort['rows'], $cohort['targets'][$target]['holdout']['test']), 50) as $batch) {
                $queries = array_map(fn ($row) => array_intersect_key($row, array_flip(['vector', 'feature_weights', 'decision_at_ms'])), $batch);
                $probs = $definition->probabilities($fit['state'], $queries, $target, $fit['settings']);
                foreach ($batch as $i => $row) {
                    $observations[] = FairTournamentMetrics::observation($row, $target, TournamentComparison::TARGETS[$target], $probs[$i], $fit['minimum_probability']);
                }
            }
            expect(ComparisonDigest::hash($observations))->toBe($candidate['holdout']['observations_sha256']);
        }
        expect($task['research_leader'])->not->toBeNull();
    }

    // Publication must occur after the production artifact and the entire frozen holdout.
    $this->travelTo('2024-01-01 04:05:30 UTC');
    foreach (range(240, 255) as $minute) {
        IntelligenceFixtures::feature($minute, ($minute % 3) / 2);
    }
    $service = app(FairShadowSession::class);
    $outcome = $service->publish($id, 'outcome', 3, '5');
    $action = $service->publish($id, 'action', 3, '5');
    expect($service->capture($outcome))->toBe(0);
    $this->travelTo('2024-01-01 04:06:10 UTC');
    $this->artisan('trademinator:fair-shadow', ['mode' => 'capture'])->assertSuccessful();
    $this->artisan('trademinator:fair-shadow', ['mode' => 'capture'])->assertSuccessful();
    Queue::assertPushed(RunFairShadow::class, 2);
    foreach (Queue::pushed(RunFairShadow::class) as $job) {
        $job->handle($service);
        $job->handle($service);
    }
    $this->assertDatabaseCount('fair_shadow_observations', 2);
    $this->artisan('trademinator:fair-shadow', ['mode' => 'labels'])->assertSuccessful();
    $labelJob = Queue::pushed(RunFairShadow::class, fn ($job) => $job->mode === 'labels')->first();
    expect($labelJob)->not->toBeNull();
    $labelJob->handle($service);
    $this->assertDatabaseCount('algorithmic_label_sets', 1);
    expect(DB::table('fair_shadow_sessions')->where('session_id', $action)->value('label_build_as_of_ms'))->toBeNull();
    foreach ([$outcome, $action] as $session) {
        $p = $service->inspect($session);
        expect($p['counts']['paired'])->toBe(1)->and($p['counts']['unrecorded_candles'])->toBe(2);
        expect($service->score($session))->toBe(0);
    }
    // Skip the 04:07 capture window, then record 04:08 prospectively.
    $this->travelTo('2024-01-01 04:08:10 UTC');
    foreach ([$outcome, $action] as $session) {
        expect($service->capture($session))->toBe(2);
        expect($service->capture($session))->toBe(0);
    }
    $this->assertDatabaseCount('fair_shadow_observations', 6);
    $this->travelTo('2024-01-01 04:12:00 UTC');
    // Independent persisted Action label-set fixture: first label matures after
    // capture; the second was already mature when the prediction was recorded.
    $stamp1 = IntelligenceFixtures::START + 245 * 60000;
    $stamp2 = IntelligenceFixtures::START + 247 * 60000;
    app(AlgorithmicLabelSets::class)->publish('kraken', 'BTC/USD', '1m', now()->getTimestampMs(), [
        'as_of_ms' => now()->getTimestampMs(), 'action' => $source['action_label_analysis'],
        'action_labels' => [$stamp1 => 'buy', $stamp2 => 'sell'],
        'action_available_at_ms' => [$stamp1 => $stamp1 + 180000, $stamp2 => $stamp2 + 60000],
    ]);
    expect($service->score($outcome))->toBe(5)->and($service->score($outcome))->toBe(0);
    expect($service->score($action))->toBe(5)->and($service->score($action))->toBe(0);
    $o = $service->inspect($outcome);
    $a = $service->inspect($action);
    expect($o['counts'])->toMatchArray(['paired' => 2, 'missed' => 1, 'scored' => 2, 'invalid_labels' => 0])
        ->and($a['counts'])->toMatchArray(['paired' => 2, 'missed' => 1, 'scored' => 1, 'invalid_labels' => 1])
        ->and($o['paper']['marked_candles'])->toBe(3)
        ->and($a['paper']['marked_candles'])->toBe(3)
        ->and($o['complete_paired_evidence'])->toBeFalse()
        ->and($o['relative_quality']['reason'])->toBe('paired_evidence_incomplete')
        ->and($a['relative_quality']['quality_gate_passed'])->toBeNull()
        ->and($a['production_eligible'])->toBeFalse();
    foreach (DB::table('fair_shadow_observations')->where('status', 'paired')->get() as $row) {
        $point = json_decode($row->evidence, true);
        expect($point['fill_open_ms'])->toBeGreaterThan($point['recorded_at_ms'])
            ->and($point['recorded_at_ms'])->toBeGreaterThanOrEqual($point['decision_at_ms']);
    }
    expect($a['status'])->toBe('closed')->and($o['status'])->toBe('closed');
    expect($service->score($action))->toBe(0);
    $complete = $service->publish($id, 'outcome', 1, '5');
    $this->travelTo('2024-01-01 04:13:10 UTC');
    expect($service->capture($complete))->toBe(1);
    $this->travelTo('2024-01-01 04:16:00 UTC');
    expect($service->score($complete))->toBe(2);
    $confirmed = $service->inspect($complete);
    expect($confirmed['status'])->toBe('closed')->and($confirmed['complete_paired_evidence'])->toBeTrue()
        ->and($confirmed['relative_quality']['basis'])->toBe('actual_pinned_current_incumbent_prospective_pairs')
        ->and($confirmed['relative_quality']['production_eligible'])->toBeFalse()
        ->and($confirmed['production_eligible'])->toBeFalse();
    $stop = $service->publish($id, 'action', 1, '5');
    expect($service->stop($stop))->toBeTrue()->and($service->capture($stop))->toBe(0);
    $this->assertDatabaseHas('intelligence_heads', ['market_key' => $head->market_key, 'model_id' => $head->model_id]);
    $this->assertDatabaseCount('intelligence_models', 1);
    $this->assertDatabaseEmpty('market_signals');
    $this->assertDatabaseEmpty('client_paper_accounts');
    $this->assertDatabaseEmpty('client_paper_events');
    $this->assertDatabaseEmpty('tournament_shadow_models');

    // An altered fitted blob cannot be published or used for future inference.
    $pointer = $report['tasks']['outcome']['candidates'][$report['tasks']['outcome']['research_leader']]['holdout']['evaluated_fit'];
    DB::table('tournament_evaluated_fits')->where('step_id', $pointer['step_id'])->update(['artifact_base64' => 'dGFtcGVy']);
    expect(fn () => $fits->load($id, $pointer))->toThrow(RuntimeException::class, 'checksum');

    $purge = app(MarketPurge::class);
    $plan = $purge->plan('kraken', 'BTC/USD');
    expect($plan['counts']['tournament_evaluated_fits'])->toBe(8)
        ->and($plan['counts']['fair_shadow_observations'])->toBe(7);
    $purge->applyDatabase($plan);
    foreach (['tournament_evaluated_fits', 'fair_shadow_sessions', 'fair_shadow_observations', 'fair_shadow_labels', 'fair_shadow_paper_bars'] as $table) {
        $this->assertDatabaseEmpty($table);
    }
})->skip(fn () => extension_loaded('tensor'), 'Native tensor deterministic fitting is not qualified.');

it('refuses to publish a historical fair report without exact retained fitted evidence', function () {
    $source = fairShadowSource();
    $hash = app(TournamentComparison::class)->freeze($source['dataset_id'], 240);
    $report = app(FairResearchTournament::class)->run($hash, 90, isolate: false);
    expect($report['tasks']['action']['research_leader'])->not->toBeNull();
    expect(fn () => app(FairShadowSession::class)->publish($report['run_id'], 'action', 3, '5'))
        ->toThrow(RuntimeException::class, 'Exact evaluated fit unavailable');
    $this->assertDatabaseEmpty('fair_shadow_sessions');
})->skip(fn () => extension_loaded('tensor'), 'Native tensor deterministic fitting is not qualified.');

it('charges identical paper fees and slippage and measures close-mark drawdown without bridging gaps', function () {
    $policy = ['initial_quote' => '10000', 'fee_bps' => '20', 'slippage_bps' => '5'];
    $observations = [
        100 => ['status' => 'paired', 'paper_actions' => ['challenger' => 'buy', 'incumbent' => 'hodl']],
        200 => ['status' => 'paired', 'paper_actions' => ['challenger' => 'sell', 'incumbent' => 'hodl']],
    ];
    $bars = [100 => ['open' => '100', 'close' => '90'], 200 => ['open' => '110', 'close' => '100']];
    $p = app(FairShadowPaper::class)->replay($observations, $bars, $policy);
    expect($p['marked_candles'])->toBe(2)->and($p['accounts']['challenger']['trades'])->toBe(2)
        ->and((float) $p['accounts']['challenger']['fees_quote'])->toBeGreaterThan(0)
        ->and((float) $p['accounts']['challenger']['slippage_quote'])->toBeGreaterThan(0)
        ->and($p['accounts']['challenger']['drawdown'])->toBeGreaterThan(0.1)
        ->and($p['accounts']['challenger']['net_return'])->toBeGreaterThan(0.09)
        ->and($p['accounts']['incumbent']['net_return'])->toEqual(0.0);
    $gap = app(FairShadowPaper::class)->replay($observations, [200 => $bars[200]], $policy);
    expect($gap['status'])->toBe('incomplete')->and($gap['marked_candles'])->toBe(0)->and($gap['accounts'])->toBeNull();
});
