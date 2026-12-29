<?php

use App\Domain\Intelligence\ComparisonDigest;
use App\Domain\Intelligence\DistributedTournament;
use App\Domain\Intelligence\EvaluatedResearchFit;
use App\Domain\Intelligence\FairShadowPaper;
use App\Domain\Intelligence\FairShadowSession;
use App\Domain\Intelligence\FairTournamentMetrics;
use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\MarketIntelligence;
use App\Domain\Intelligence\ModelPromotionPolicy;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\SignalDecisionMatrix;
use App\Domain\Intelligence\TournamentComparison;
use App\Domain\Intelligence\WeeklyAction;
use App\Domain\Intelligence\WeeklyQualification;
use App\Domain\Intelligence\WeeklyTournament;
use App\Domain\Research\DatasetStore;
use App\Jobs\EvaluateTournamentStep;
use App\Models\Exchange;
use App\Models\Market;
use App\Models\MarketFeed;
use App\Models\MarketSubscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\IntelligenceFixtures;

beforeEach(function () {
    $root = sys_get_temp_dir().'/trademinator-weekly-'.Str::uuid7();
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

function weeklySource(bool $challenger = true, int $size = 240): array
{
    $source = IntelligenceFixtures::snapshot($size);
    $dir = app(DatasetStore::class)->directory($source['dataset_id']);
    $rows = array_map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($dir.'/rows.jsonl'));
    IntelligenceFixtures::balanceMarket($rows);
    foreach ($rows as $i => &$row) {
        if ($challenger) {
            $row['vector'][0] = $i >= 50 && $i < 180 && $i % 7 === 0 ? [0.26, 0.28, 0.74][$i % 3] : ($i % 3) / 2;
        }
        $row['action_label_available_at_ms'] = $row['label_available_at_ms'];
        $row['label'] = ['buy' => 'super_bear', 'hodl' => 'neutral', 'sell' => 'super_bull'][$row['action_label']];
    }
    unset($row);
    $bytes = implode('', array_map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR)."\n", $rows));
    $source['normalization'] = 'fixed_m2_v1_no_fitting';
    $source['rows_sha256'] = hash('sha256', $bytes);
    $source['action_label_analysis'] = ['taker_fee' => 0.002, 'history_policy' => 'all_available_eligible_history', 'formula' => 'H=round(sum(d*freq)/sum(freq))'];
    file_put_contents($dir.'/rows.jsonl', $bytes);
    file_put_contents($dir.'/manifest.json', json_encode($source, JSON_THROW_ON_ERROR));
    DB::table('research_datasets')->where('dataset_id', $source['dataset_id'])->update(['manifest' => json_encode($source, JSON_THROW_ON_ERROR)]);

    return $source;
}

function finishWeeklyRun(string $id): array
{
    $service = app(DistributedTournament::class);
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

function weeklyMarket(bool $challenger = true): array
{
    $source = weeklySource($challenger);
    $model = app(IntelligenceTrainer::class)->train($source['dataset_id']);
    expect($model['status'])->toBe('ready');
    $market = Market::query()->create(['exchange_id' => Exchange::query()->sole()->getKey(), 'symbol' => 'BTC/USD', 'tick_size' => '0.01']);
    MarketFeed::query()->create(['market_id' => $market->getKey(), 'selected_period' => '1m', 'status' => 'active']);
    MarketSubscription::query()->create(['user_id' => User::factory()->create()->getKey(), 'market_id' => $market->getKey(), 'active' => true]);

    return $model;
}

it('retains a defending winner without creating a redundant shadow or another model', function () {
    weeklyMarket(false);
    $this->travelTo('2024-01-06 13:00:00 UTC');
    $weekly = app(WeeklyTournament::class);
    config(['intelligence.enabled' => false]);
    $weekly->tick(4);
    $this->assertDatabaseEmpty('weekly_tournament_cycles');
    config(['intelligence.enabled' => true]);
    $weekly->tick(4);
    $id = DB::table('weekly_tournament_cycles')->sole()->run_id;
    finishWeeklyRun($id);
    $weekly->tick(4);
    $weekly->tick(4);
    $this->assertDatabaseHas('weekly_tournament_cycles', ['state' => 'retained', 'reason' => 'incumbent_won_tournament']);
    $this->assertDatabaseCount('intelligence_models', 1);
    $this->assertDatabaseEmpty('fair_shadow_sessions');
})->skip(fn () => extension_loaded('tensor'), 'Native tensor deterministic fitting is not qualified.');

it('qualifies an exact fit without a sale, switches only on Saturday and keeps its policy across refreshes', function () {
    weeklyMarket();
    $this->travelTo('2024-01-06 11:30:00 UTC');
    expect(WeeklyTournament::switchWindow())->toBeTrue();
    expect(WeeklyTournament::intakeWindow())->toBeFalse();
    $this->artisan('trademinator:tournament-weekly')->assertSuccessful();
    $this->assertDatabaseEmpty('weekly_tournament_cycles');
    $this->travelTo('2024-01-06 13:00:00 UTC');
    $this->artisan('trademinator:tournament-weekly', ['--dry-run' => true])->expectsOutputToContain('Ready source kraken BTC/USD')->assertSuccessful();
    $this->assertDatabaseEmpty('weekly_tournament_cycles');
    $weekly = app(WeeklyTournament::class);
    $weekly->tick(4);
    $weekly->tick(4);
    $cycle = DB::table('weekly_tournament_cycles')->sole();
    expect($cycle->reason)->toBe('distributed_tournament_started');
    $this->assertDatabaseCount('tournament_distributed_runs', 1);
    $report = finishWeeklyRun($cycle->run_id);
    $this->travelTo('2024-01-06 13:05:30 UTC');
    IntelligenceFixtures::feature(5 * 1440 + 13 * 60 + 4, 0.5);
    $weekly->tick(4);
    $cycle = DB::table('weekly_tournament_cycles')->sole();
    expect($cycle->state)->toBe('observing');
    $store = app(ModelStore::class);
    $incumbent = $store->forPrediction($cycle->incumbent_id);
    $this->assertDatabaseCount('fair_shadow_sessions', 1);
    $this->assertDatabaseCount('intelligence_models', 1);
    $session = app(FairShadowSession::class)->inspect($cycle->session_id);
    $cohort = app(TournamentComparison::class)->load($session['manifest']['cohort_sha256']);
    $split = $cohort['targets']['action']['holdout'];
    // Each adapter must produce the same response as the isolated evaluator before any activation.
    foreach ($report['tasks']['action']['candidates'] as $name => $candidate) {
        $result = $candidate['holdout'];
        $pointer = $result['evaluated_fit'];
        $encoded = app(EvaluatedResearchFit::class)->verified($cycle->run_id, $pointer)['encoded'];
        $testSession = [...$session, 'dataset_id' => $cycle->dataset_id, 'source_rows_sha256' => $cohort['source_rows_sha256'],
            'manifest' => [...$session['manifest'], 'algorithm' => $name, 'variant_id' => $candidate['selected_variant'], 'fit' => $pointer]];
        $artifact = WeeklyAction::activate($incumbent, $testSession, $encoded, WeeklyAction::holdout($result, $split));
        $adapter = WeeklyAction::restore($artifact);
        $prediction = $adapter->predict($artifact, ['vector' => $cohort['rows'][$split['test'][0]]['vector']], now()->getTimestampMs() + 60000);
        expect($prediction['reason'])->toBe($result['observations'][0]['reason'])
            ->and($prediction['action'])->toBe($result['observations'][0]['predicted'] ?? 'hodl');
        $artifact['weekly_action_fit']['base64'] = 'broken';
        expect(fn () => $adapter->verify($artifact))->toThrow(RuntimeException::class);
    }
    $this->travelTo('2024-01-10 12:00:00 UTC');
    closeWeeklyFixture($session);
    $weekly->tick(4);
    $cycle = DB::table('weekly_tournament_cycles')->sole();
    expect($cycle->reason)->toBe('qualified');
    $this->assertDatabaseCount('fair_shadow_sessions', 1);
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->user_id]);
    $this->actingAs($owner)->get('/owner/tournaments/'.$cycle->run_id)->assertOk()
        ->assertSee('Evidence already sufficient')->assertSee($cycle->session_id);
    $this->get('/owner/tournaments/shadow/'.$cycle->session_id)->assertOk()->assertSee('Saturday decision');
    expect(fn () => $store->activateWeekly($cycle->cycle_id))->toThrow(RuntimeException::class, 'Saturday');
    $this->assertDatabaseCount('intelligence_models', 1);
    $this->travelTo('2024-01-13 11:05:00 UTC');
    config(['exchange_fees.taker_overrides.kraken.rate' => 0.004]);
    expect(fn () => $store->activateWeekly($cycle->cycle_id))->toThrow(RuntimeException::class, 'Stale');
    config(['exchange_fees.taker_overrides.kraken.rate' => 0.002]);
    DB::beginTransaction();
    try {
        DB::table('weekly_tournament_events')->where('state', 'qualified')->update(['sha256' => str_repeat('0', 64)]);
        expect(fn () => $store->activateWeekly($cycle->cycle_id))->toThrow(RuntimeException::class, 'Stale');
        $this->assertDatabaseHas('intelligence_heads', ['model_id' => $cycle->incumbent_id]);
    } finally {
        DB::rollBack();
    }
    $forecast = DB::table('intelligence_outcome_heads')->value('outcome_id');
    $weekly->tick(4);
    expect(DB::table('intelligence_outcome_heads')->value('outcome_id'))->toBe($forecast);
    $saved = DB::table('weekly_tournament_cycles')->where('cycle_id', $cycle->cycle_id)->first();
    expect($saved->reason)->toBe('saturday_action_switch');
    $live = $store->currentForPrediction('kraken', 'BTC/USD', '1m');
    expect($live['model_id'])->toBe($saved->activated_id)
        ->and($live['action']['algorithmic']['algorithm'])->toBe($report['tasks']['action']['research_leader'])
        ->and($live['outcome']['algorithmic']['algorithm'])->toBe('weighted_knn')
        ->and($live['weekly_action_fit']['sha256'])->toBe($session['manifest']['fit']['sha256'])
        ->and($store->currentReport('kraken', 'BTC/USD', '1m'))->not->toHaveKey('weekly_action_fit');
    $this->assertDatabaseHas('weekly_tournament_cycles', ['state' => 'activated', 'activated_id' => $live['model_id']]);
    expect(fn () => $store->activateWeekly($cycle->cycle_id))->toThrow(RuntimeException::class);
    $prediction = WeeklyAction::restore($live)->predict($live, ['vector' => [0.0]], now()->getTimestampMs() + 60000);
    expect($prediction['action'])->toBe('buy');
    $signal = app(MarketIntelligence::class)->inferPayload($live,
        ['features' => ['candle.body' => 0.0]], [], now()->getTimestampMs() + 60000, []);
    expect($signal['algorithm_diagnostics']['action']['algorithm'])->toBe($report['tasks']['action']['research_leader']);
    $this->actingAs($owner)->get('/owner/tournaments/categories/market-action?scope=weekly&q='.$cycle->session_id)->assertOk()
        ->assertSee($live['model_id'])->assertSee('0 sales')->assertSee('Saturday decisions')->assertDontSee('artifact_base64');
    $next = weeklySource(true, 243);
    $refresh = app(IntelligenceTrainer::class)->train($next['dataset_id']);
    expect($refresh['action']['algorithmic']['algorithm'])->toBe($report['tasks']['action']['research_leader'])
        ->and($store->currentReport('kraken', 'BTC/USD', '1m')['model_id'])->toBe($refresh['model_id']);
    expect(ModelPromotionPolicy::mayPromote($incumbent, $refresh))->toBeFalse();
    $this->travelTo('2024-01-13 13:00:00 UTC');
    $weekly->monitor(4);
    $this->assertDatabaseHas('weekly_tournament_cycles', ['cycle_id' => $cycle->cycle_id, 'health' => 'verified']);
    $this->travelTo('2024-01-22 13:00:00 UTC');
    $weekly->monitor(4);
    $this->assertDatabaseHas('weekly_tournament_cycles', ['cycle_id' => $cycle->cycle_id, 'health' => 'verified']);
    $this->assertDatabaseHas('intelligence_heads', ['model_id' => $refresh['model_id']]);
})->skip(fn () => extension_loaded('tensor'), 'Native tensor deterministic fitting is not qualified.');
// Complete, balanced labels give both sides equal precision. Only the challenger holds inventory.
function closeWeeklyFixture(array $session): void
{
    $m = $session['manifest'];
    $buy = FairTournamentMetrics::prediction(TournamentComparison::TARGETS['action'], ['buy' => 1.0], 0.6);
    $sell = FairTournamentMetrics::prediction(TournamentComparison::TARGETS['action'], ['sell' => 1.0], 0.6);
    $id = $session['session_id'];
    $batch = [];
    $encode = static function (array $data): array {
        $bytes = ComparisonDigest::encode($data);

        return ['evidence' => $bytes, 'evidence_sha256' => hash('sha256', $bytes)];
    };
    for ($i = 0; $i < $m['expected_candles']; $i++) {
        $at = $m['first_decision_ms'] + $i * 60000;
        $key = ['session_id' => $id, 'decision_at_ms' => $at];
        $pair = ['decision_at_ms' => $at, 'recorded_at_ms' => $at + 1000, 'fill_open_ms' => $at + 60000, 'decision_policy' => SignalDecisionMatrix::VERSION,
            'history_revision' => 0, 'status' => 'paired', 'challenger' => $buy, 'incumbent' => $sell, 'paper_actions' => ['challenger' => 'buy', 'incumbent' => 'sell']];
        $obs = $encode($pair);
        $batch['fair_shadow_observations'][] = [...$key, ...$obs, 'recorded_at_ms' => $at + 1000, 'status' => 'paired'];
        $common = ['decision_at_ms' => $at, 'observation_sha256' => $obs['evidence_sha256'], 'history_revision' => 0, 'as_of_ms' => $at + 180000];
        $label = ['status' => 'scored', 'available_at_ms' => $at + 180000, 'scored_at_ms' => $at + 180000];
        $batch['fair_shadow_labels'][] = [...$key, ...$label, ...$encode([...$common, ...$label, 'actual' => $i % 2 ? 'sell' : 'buy'])];
        $batch['fair_shadow_paper_bars'][] = [...$key, 'recorded_at_ms' => $at + 180000, ...$encode([...$common,
            'at' => $at + 60000, 'fill_open_ms' => $at + 60000, 'open' => '10', 'close' => '10', 'high' => '10', 'low' => '10',
            'buy_limit' => '1000', 'volume' => '1000', 'delta' => '0'])];
        if ($i % 50 === 49 || $i + 1 === $m['expected_candles']) {
            foreach ($batch as $table => $rows) {
                DB::table($table)->insert($rows);
            }
            $batch = [];
        }
    }
    DB::table('fair_shadow_sessions')->where('session_id', $id)->update(['status' => 'closed', 'active_key' => null]);
}
it('compares net realized quote profit then exact base balances only after all paired gates', function () {
    $wallet = ['realized_profit' => '0', 'base' => '1', 'sells' => 0];
    $s = ['status' => 'closed', 'manifest' => ['target' => 'action', 'version' => FairShadowSession::VERSION, 'decision_policy' => SignalDecisionMatrix::VERSION],
        'complete_paired_evidence' => true, 'incumbent_still_current' => true, 'history_integrity_current' => true,
        'relative_quality' => ['quality_gate_passed' => true], 'paper' => ['basis' => FairShadowPaper::EXECUTION,
            'accounts' => ['incumbent' => $wallet, 'challenger' => $wallet]]];
    expect(WeeklyQualification::verdict($s))->toBe('profit_and_inventory_tied');
    $s['paper']['accounts']['challenger']['base'] = '2';
    expect(WeeklyQualification::verdict($s))->toBe('qualified');
    $s['paper']['accounts']['incumbent']['realized_profit'] = '0.000001';
    expect(WeeklyQualification::verdict($s))->toBe('incumbent_won_shadow');
    $s['paper']['accounts']['challenger']['realized_profit'] = '0.000002';
    $s['paper']['accounts']['challenger']['base'] = '0';
    expect(WeeklyQualification::verdict($s))->toBe('qualified');
    foreach (['history_integrity_current', 'incumbent_still_current', 'complete_paired_evidence'] as $gate) {
        expect(WeeklyQualification::verdict([...$s, $gate => false]))->toBe('incomplete_or_invalid_evidence');
    }
    $s['relative_quality']['quality_gate_passed'] = false;
    expect(WeeklyQualification::verdict($s))->toBe('directional_precision_not_established');
    $s['manifest']['target'] = 'outcome';
    expect(WeeklyQualification::verdict($s))->toBe('incomplete_or_invalid_evidence');
});

it('keeps Toronto Saturday boundaries through daylight saving changes', function (string $time, bool $open) {
    $this->travelTo($time);
    expect(WeeklyTournament::switchWindow())->toBe($open);
})->with([
    ['2024-01-06 10:59:59 UTC', false], ['2024-01-06 11:00:00 UTC', true],
    ['2024-07-06 09:59:59 UTC', false], ['2024-07-06 10:00:00 UTC', true],
    ['2024-07-07 03:59:59 UTC', true], ['2024-07-07 04:00:00 UTC', false],
]);
it('freezes fresh closed features without retraining the published baseline', function () {
    $before = weeklyMarket();
    $this->travelTo('2024-01-06 13:00:00 UTC');
    IntelligenceFixtures::candles(480);
    $counts = app(WeeklyTournament::class)->tick(4);
    $cycle = DB::table('weekly_tournament_cycles')->sole();
    expect($counts['errors'])->toBe(0)
        ->and($cycle->incumbent_id)->toBe($before['model_id'])
        ->and($cycle->dataset_id)->not->toBe($before['dataset_id']);
    $manifest = app(DatasetStore::class)->manifest($cycle->dataset_id);
    expect($manifest['from_ms'])->toBe(0)
        ->and($manifest['as_of_ms'])->toBeGreaterThan($before['trained_as_of_ms'])
        ->and($manifest['keys'])->toBe($before['keys']);
    $this->assertDatabaseCount('intelligence_models', 1);
});

it('expires an approval before it can be repeated on a later Saturday', function () {
    $now = now()->getTimestampMs();
    $m = ['last_decision_ms' => $now - 86400000, 'published_at_ms' => $now - 5 * 86400000, 'score_until_ms' => $now + 2 * 86400000];
    expect(WeeklyQualification::fresh($m))->toBeTrue()
        ->and(WeeklyQualification::fresh([...$m, 'last_decision_ms' => $now - 7 * 86400000]))->toBeFalse()
        ->and(WeeklyQualification::fresh([...$m, 'score_until_ms' => $now + 3 * 86400000]))->toBeFalse();
});
