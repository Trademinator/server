<?php

use App\Domain\Features\FeatureEngine;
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
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\NormalizedVector;
use App\Domain\Intelligence\SignalDecisionMatrix;
use App\Domain\Intelligence\TournamentBalanceComparison;
use App\Domain\Intelligence\TournamentBalanceReplay;
use App\Domain\Intelligence\TournamentComparison;
use App\Domain\Intelligence\TournamentProfit;
use App\Domain\MarketData\MarketPurge;
use App\Domain\Research\DatasetStore;
use App\Domain\Research\SemanticLabels;
use App\Jobs\EvaluateTournamentStep;
use App\Jobs\RunFairShadow;
use App\Models\User;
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

function fairShadowSource(bool $conflictingOutcomes = false): array
{
    $source = IntelligenceFixtures::snapshot(240);
    $dir = app(DatasetStore::class)->directory($source['dataset_id']);
    $rows = array_map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($dir.'/rows.jsonl'));
    IntelligenceFixtures::balanceMarket($rows);
    foreach ($rows as &$row) {
        $row['action_label_available_at_ms'] = $row['label_available_at_ms'];
        if ($conflictingOutcomes) {
            $row['label'] = ['buy' => 'super_bear', 'hodl' => 'neutral', 'sell' => 'super_bull'][$row['action_label']];
        }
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
    $source = fairShadowSource(conflictingOutcomes: true);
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
    expect(fn () => $service->publish($id, 'action', 3, '20'))->toThrow(RuntimeException::class, '5 bps');
    $this->assertDatabaseEmpty('fair_shadow_sessions');
    $outcome = $service->publish($id, 'outcome', 3, '5');
    $action = $service->publish($id, 'action', 3, '5');
    $policy = $service->inspect($action)['manifest']['paper'];
    expect($policy['rules'])->toBe($report['tasks']['action']['balance_policy']['rules'])
        ->and($policy['initial_quote'])->toBe('1000')
        ->and($policy)->not->toHaveKey('windows')->not->toHaveKey('missing');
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
    $actionPoint = json_decode(DB::table('fair_shadow_observations')->where('session_id', $action)->value('evidence'), true);
    expect($actionPoint['decision_policy'])->toBe(SignalDecisionMatrix::VERSION)
        ->and($actionPoint['incumbent']['predicted'])->toBe('sell')
        ->and($actionPoint['incumbent_other_target']['predicted'])->toBe('super_bull')
        ->and($actionPoint['paper_actions']['incumbent'])->toBe('sell');
    $outcomePoint = json_decode(DB::table('fair_shadow_observations')->where('session_id', $outcome)->value('evidence'), true);
    expect($outcomePoint['paper_actions'])->toMatchArray(['incumbent' => 'sell', 'challenger' => 'sell']);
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
        ->and($o['paper']['basis'])->toBe(FairShadowPaper::EXECUTION)
        ->and($o['paper']['accounts']['incumbent'])->toBe($o['paper']['accounts']['challenger'])
        ->and($a['paper']['comparison'])->toBeNull()
        ->and($a['paper']['marked_candles'])->toBe(3)
        ->and($o['complete_paired_evidence'])->toBeFalse()
        ->and($o['relative_quality']['reason'])->toBe('paired_evidence_incomplete')
        ->and($a['relative_quality']['quality_gate_passed'])->toBeNull()
        ->and($a['production_eligible'])->toBeFalse();
    $firstFrame = json_decode(DB::table('fair_shadow_paper_bars')->where('session_id', $action)
        ->orderBy('decision_at_ms')->value('evidence'), true);
    expect($firstFrame['at'])->toBe(IntelligenceFixtures::START + 247 * 60000)
        ->and($firstFrame['high'])->toBe('11')
        ->and($firstFrame['low'])->toBe('9')
        ->and(bccomp($firstFrame['buy_limit'], '0.03', 24))->toBe(0)
        ->and(bccomp($firstFrame['delta'], '0', 24))->toBe(0);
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

it('cancels a legacy shadow session on policy change while preserving its recorded decisions', function () {
    $this->travelTo('2024-01-01 04:06:10 UTC');
    $id = (string) Str::uuid7();
    $run = (string) Str::uuid7();
    $step = (string) Str::uuid7();
    $first = IntelligenceFixtures::START + 245 * 60000;
    $market = ModelStore::marketKey('kraken', 'BTC/USD', '1m');
    $manifest = [
        'version' => FairShadowSession::LEGACY_VERSION, 'run_id' => $run, 'target' => 'action',
        'fit' => ['step_id' => $step], 'exchange' => 'kraken', 'symbol' => 'BTC/USD', 'period' => '1m',
        'feature_version' => FeatureEngine::VERSION, 'normalization' => NormalizedVector::VERSION,
        'label_definition' => (new SemanticLabels(2, 3))->metadata(),
        'first_decision_ms' => $first, 'last_decision_ms' => $first + 120000,
        'score_until_ms' => $first + 3600000, 'published_at_ms' => $first - 60000,
        'expected_candles' => 3,
        'paper' => ['initial_quote' => '10000', 'fee_bps' => '20', 'slippage_bps' => '5'],
    ];
    $bytes = ComparisonDigest::encode($manifest);
    DB::table('intelligence_tournament_runs')->insert([
        'run_id' => $run, 'dataset_id' => (string) Str::uuid7(), 'market_key' => $market,
        'status' => 'completed', 'manifest_sha256' => hash('sha256', '{}'), 'manifest' => '{}', 'created_at' => now(),
    ]);
    DB::table('fair_shadow_sessions')->insert([
        'session_id' => $id, 'run_id' => $run, 'market_key' => $market, 'active_key' => hash('sha256', $id),
        'status' => 'collecting', 'target' => 'action', 'fit_step_id' => $step,
        'manifest_sha256' => hash('sha256', $bytes), 'manifest' => $bytes,
        'next_decision_ms' => $first + 60000, 'last_decision_ms' => $manifest['last_decision_ms'],
        'score_until_ms' => $manifest['score_until_ms'], 'created_at' => now(), 'updated_at' => now(),
    ]);
    $point = [
        'decision_at_ms' => $first, 'recorded_at_ms' => $first + 10000, 'fill_open_ms' => $first + 60000,
        'status' => 'paired', 'reason' => null, 'history_revision' => 0,
        'paper_actions' => ['incumbent' => 'hodl', 'challenger' => 'hodl'],
    ];
    $evidence = ComparisonDigest::encode($point);
    DB::table('fair_shadow_observations')->insert([
        'session_id' => $id, 'decision_at_ms' => $first, 'recorded_at_ms' => $point['recorded_at_ms'],
        'status' => 'paired', 'reason' => null, 'evidence' => $evidence, 'evidence_sha256' => hash('sha256', $evidence),
    ]);
    $service = app(FairShadowSession::class);

    $captured = $service->capture($id);

    expect($captured)->toBe(1);
    $this->assertDatabaseHas('fair_shadow_sessions', ['session_id' => $id, 'status' => 'cancelled', 'active_key' => null]);
    $this->assertDatabaseHas('fair_shadow_observations', [
        'session_id' => $id, 'decision_at_ms' => $first + 60000,
        'status' => 'unavailable', 'reason' => 'decision_policy_changed',
    ]);
    expect(DB::table('fair_shadow_observations')->where('session_id', $id)->where('decision_at_ms', $first)->value('evidence'))
        ->toBe($evidence);
    $inspection = $service->inspect($id);
    expect($inspection['counts'])->toMatchArray(['paired' => 1, 'unavailable' => 1, 'unrecorded_candles' => 1]);
    expect($inspection['paper']['basis'])->toBe('automatic_target_substitution_same_other_target_matrix_next_future_open_close_mark');
    expect($inspection['complete_paired_evidence'])->toBeFalse()
        ->and($inspection['incumbent_still_current'])->toBeFalse()
        ->and($inspection['relative_quality']['reason'])->toBe('decision_policy_changed')
        ->and($inspection['relative_quality']['quality_gate_passed'])->toBeNull();
    expect($service->capture($id))->toBe(0);

    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->user_id]);
    $this->actingAs($owner)->get('/owner/tournaments/shadow/'.$id)->assertOk()
        ->assertSee('Historical decision matrix policy')
        ->assertSee('Relative quality pending / unavailable')
        ->assertSee('Pinned head has changed or is unavailable')
        ->assertDontSee('Relative quality passed');
});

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

it('computes the weekly observation count in candles', function (string $period, int $expected) {
    expect(app(FairShadowSession::class)->defaultCandles($period))->toBe($expected);
})->with([
    'four hours' => ['4h', 30],
    'one hour' => ['1h', 120],
    'daily' => ['1d', 5],
    'one minute, capped' => ['1m', 2400],
]);

it('releases incomplete sessions at seven days without discarding evidence or changing production', function () {
    $source = fairShadowSource(conflictingOutcomes: true);
    app(IntelligenceTrainer::class)->train($source['dataset_id']);
    $head = DB::table('intelligence_heads')->first();
    $run = completeFairShadowRun(app(TournamentComparison::class)->freeze($source['dataset_id'], 240));
    $this->travelTo('2024-01-01 04:05:30 UTC');
    foreach (range(240, 250) as $minute) {
        IntelligenceFixtures::feature($minute, ($minute % 3) / 2);
    }
    $service = app(FairShadowSession::class);
    $this->artisan('trademinator:fair-shadow', ['mode' => 'publish', 'id' => $run['run_id'], '--target' => 'outcome'])->assertSuccessful();
    $collecting = DB::table('fair_shadow_sessions')->value('session_id');
    $manifest = $service->inspect($collecting)['manifest'];
    expect($manifest['expected_candles'])->toBe(2400)
        ->and($manifest['score_until_ms'] - $manifest['published_at_ms'])->toBe(604800000);
    $draining = $service->publish($run['run_id'], 'action', 1, '5');
    $this->travelTo('2024-01-01 04:06:10 UTC');
    expect($service->capture($draining))->toBe(1);
    $this->travelTo('2024-01-01 04:09:10 UTC');
    expect($service->score($draining))->toBe(1);
    $this->assertDatabaseHas('fair_shadow_sessions', ['session_id' => $draining, 'status' => 'draining']);
    $this->travelTo('2024-01-08 04:05:29 UTC');
    expect($service->closeExpired())->toBe(0);

    $this->travelTo('2024-01-08 04:05:30 UTC');
    $this->artisan('trademinator:fair-shadow', ['mode' => 'capture'])->assertSuccessful();

    foreach ([$draining, $collecting] as $id) {
        $this->assertDatabaseHas('fair_shadow_sessions', ['session_id' => $id, 'status' => 'closed', 'active_key' => null]);
        $inspection = $service->inspect($id);
        expect($inspection['closed_incomplete'])->toBeTrue()
            ->and($inspection['production_eligible'])->toBeFalse()
            ->and($inspection['paper']['comparison'])->toBeNull()
            ->and($inspection['relative_quality']['quality_gate_passed'])->toBeNull()
            ->and($service->capture($id))->toBe(0)
            ->and($service->score($id))->toBe(0);
    }
    $this->assertDatabaseCount('fair_shadow_observations', 1);
    $this->assertDatabaseCount('fair_shadow_paper_bars', 1);
    $this->assertDatabaseEmpty('fair_shadow_labels');
    $this->assertDatabaseHas('intelligence_heads', ['market_key' => $head->market_key, 'model_id' => $head->model_id]);
    $this->assertDatabaseEmpty('market_signals');
    $this->assertDatabaseEmpty('client_paper_accounts');
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->user_id]);
    $this->actingAs($owner)->get('/owner/tournaments/shadow/'.$draining)
        ->assertOk()->assertSee('Closed with incomplete evidence')->assertSee('The incumbent stays in place')
        ->assertDontSee('leads on realized profit');
    $this->get('/owner/tournaments/categories/market-action?scope=shadow')->assertOk()->assertSee('Closed · incomplete');
})->skip(fn () => extension_loaded('tensor'), 'Native tensor deterministic fitting is not qualified.');

it('compares independent shadow wallets by realized sales using the tournament order and fee rules', function () {
    $policy = FairShadowPaper::policy([
        'status' => 'ready', 'version' => TournamentBalanceComparison::VERSION, 'initial_quote' => '1000',
        'profit' => TournamentProfit::identity(),
        'policy' => 'two_order', 'base_asset' => 'XRP', 'quote_asset' => 'USD', 'slippage_bps' => '5',
        'minimum_profit' => '0', 'volume_participation' => '0.01',
        'rules' => ['fee' => '0.01', 'fee_side' => 'get', 'tick_size' => '1', 'amount_step' => '1',
            'min_amount' => '1', 'min_cost' => '1', 'min_price' => '0', 'risk_factor' => '0.25'],
    ], 'XRP/USD', '5.0');
    $observations = $bars = [];
    foreach ([10, 11, 9, 10, 11, 8] as $index => $open) {
        $decision = $index + 1;
        $observations[$decision] = [
            'status' => 'paired', 'fill_open_ms' => $decision + 1,
            'paper_actions' => ['challenger' => ['buy', 'buy', 'sell', 'sell', 'sell', 'buy'][$index], 'incumbent' => 'hodl'],
        ];
        $bars[$decision] = [
            'decision_at_ms' => $decision, 'at' => $decision + 1, 'fill_open_ms' => $decision + 1,
            'open' => (string) $open, 'close' => (string) $open, 'high' => (string) $open, 'low' => (string) $open,
            'buy_limit' => '1000', 'volume' => '1000', 'delta' => '0',
        ];
    }
    $paper = app(FairShadowPaper::class);

    $result = $paper->replay($observations, $bars, $policy);

    $wallets = $result['accounts'];
    $new = $wallets['challenger'];
    expect($wallets['incumbent']['quote'])->toBe('1000')
        ->and($new['buys'])->toBe(2)->and($new['sells'])->toBe(1)
        ->and(bccomp($new['quote'], '763.36', 24))->toBe(0)
        ->and(bccomp($new['base'], '31.44', 24))->toBe(0)
        ->and(bccomp($new['fees_quote'], '7.62', 24))->toBe(0)
        ->and(bccomp($new['realized_profit'], '18.935757575757575757575758', 24))->toBe(0)
        ->and($new['drawdown'])->toBeGreaterThan(0.02)
        ->and(FairShadowPaper::comparison($wallets))->toBe(['leader' => 'challenger', 'basis' => 'realized_profit']);
    $reference = TournamentBalanceReplay::run($policy + ['windows' => ['x' => array_values($bars)]], [
        ['split_sha256' => 'x', 'balance_actions' => 'BBSSSB', 'status' => 'evaluated'],
    ]);
    unset($reference['windows']);
    expect($new)->toMatchArray($reference);

    $partial = $bars;
    unset($partial[3]);
    $incomplete = $paper->replay($observations, $partial, $policy);
    expect($incomplete['marked_candles'])->toBe(2)->and($incomplete['first_unmarked_decision_ms'])->toBe(3)
        ->and($incomplete['accounts']['challenger']['sells'])->toBe(0);
});

it('breaks exact profit ties with inventory only and reports an unresolved tie', function () {
    $left = ['realized_profit' => '1.01', 'base' => '0.2', 'quote' => '999'];
    $right = ['realized_profit' => '1.010', 'base' => '0.3', 'quote' => '25'];
    expect(FairShadowPaper::comparison(['incumbent' => $left, 'challenger' => $right]))
        ->toBe(['leader' => 'challenger', 'basis' => 'base']);
    expect(FairShadowPaper::comparison(['incumbent' => $left, 'challenger' => $left]))
        ->toBe(['leader' => null, 'basis' => 'tie']);
    $left['realized_profit'] = '1.010000000000000000000001';
    expect(FairShadowPaper::comparison(['incumbent' => $left, 'challenger' => $right]))
        ->toBe(['leader' => 'incumbent', 'basis' => 'realized_profit']);
});

it('finishes an Action comparison early when both predictions, the label and the fill are final', function () {
    $source = fairShadowSource(conflictingOutcomes: true);
    app(IntelligenceTrainer::class)->train($source['dataset_id']);
    $run = completeFairShadowRun(app(TournamentComparison::class)->freeze($source['dataset_id'], 240));
    $this->travelTo('2024-01-01 04:05:30 UTC');
    foreach (range(240, 250) as $minute) {
        IntelligenceFixtures::feature($minute, ($minute % 3) / 2);
    }
    $service = app(FairShadowSession::class);
    $id = $service->publish($run['run_id'], 'action', 1, '5');
    $this->travelTo('2024-01-01 04:06:10 UTC');
    expect($service->capture($id))->toBe(1);
    $this->travelTo('2024-01-01 04:09:10 UTC');
    $at = IntelligenceFixtures::START + 245 * 60000;
    app(AlgorithmicLabelSets::class)->publish('kraken', 'BTC/USD', '1m', now()->getTimestampMs(), [
        'as_of_ms' => now()->getTimestampMs(), 'action' => $source['action_label_analysis'],
        'action_labels' => [$at => 'sell'], 'action_available_at_ms' => [$at => $at + 180000],
    ]);

    $service->score($id);

    $result = $service->inspect($id);
    expect($result['complete_paired_evidence'])->toBeTrue()
        ->and($result['closed_incomplete'])->toBeFalse()
        ->and($result['paper']['comparison'])->toBe(['leader' => null, 'basis' => 'tie'])
        ->and($result['production_eligible'])->toBeFalse();
    $this->assertDatabaseHas('fair_shadow_sessions', ['session_id' => $id, 'status' => 'closed', 'active_key' => null]);
})->skip(fn () => extension_loaded('tensor'), 'Native tensor deterministic fitting is not qualified.');
