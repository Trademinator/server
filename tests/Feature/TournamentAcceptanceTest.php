<?php

use App\Domain\Features\FeatureEngine;
use App\Domain\Intelligence\AlgorithmicLabelSets;
use App\Domain\Intelligence\DistributedTournament;
use App\Domain\Intelligence\FairShadowSession;
use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\SignalJournal;
use App\Domain\Intelligence\WeeklyTournament;
use App\Domain\Research\DatasetStore;
use App\Jobs\RecordMarketSignal;
use App\Models\ClientApiKey;
use App\Models\ClientMarketSetting;
use App\Models\Exchange;
use App\Models\Market;
use App\Models\MarketFeed;
use App\Models\MarketSubscription;
use App\Models\Ticker;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\IntelligenceFixtures;

beforeEach(function () {
    $root = sys_get_temp_dir().'/trademinator-acceptance-'.Str::uuid7();
    $this->acceptanceRoot = $root;
    config([
        'client.enabled' => true,
        'intelligence.max_signal_age_seconds' => 86400,
        'research.path' => $root.'/research', 'intelligence.path' => $root.'/models', 'archive.root' => $root.'/archive',
        'queue.default' => 'database', 'intelligence.tournament.connection' => 'database',
        'intelligence.knn.min_train_size' => 36, 'intelligence.knn.test_size' => 12,
        'intelligence.knn.min_validation_rows' => 5, 'intelligence.knn.min_directional_predictions' => 1,
        'intelligence.patterns.enabled' => false, 'intelligence.horizon' => 2, 'intelligence.lookback' => 3,
        'intelligence.min_horizon_distance_observations' => 1, 'lead_lag.enabled' => false,
        'human_training.enabled' => false, 'exchange_fees.taker_overrides.kraken.rate' => 0.002,
    ]);
});

afterEach(function () {
    if (isset($this->acceptanceRoot)) {
        File::deleteDirectory($this->acceptanceRoot);
    }
});

function tournamentAcceptanceDataset(int $week, int $interval, array $edges): string
{
    $source = IntelligenceFixtures::snapshot(period: '1d', start: IntelligenceFixtures::START + $week * 7 * 86400000);
    $dir = app(DatasetStore::class)->directory($source['dataset_id']);
    $rows = array_map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($dir.'/rows.jsonl'));
    IntelligenceFixtures::balanceMarket($rows);
    // Vary a few borderline inputs in the last 28 rows. All learners see identical rows.
    foreach ($rows as $i => &$row) {
        $row['action_label_available_at_ms'] = $row['label_available_at_ms'];
        if ($i >= count($rows) - 28 && $i % $interval === 0) {
            $row['vector'][0] = $edges[$i % 3];
        }
    }
    unset($row);
    $bytes = implode('', array_map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR)."\n", $rows));
    $source['normalization'] = 'fixed_m2_v1_no_fitting';
    $source['rows_sha256'] = hash('sha256', $bytes);
    $source['action_label_analysis'] = [
        'taker_fee' => 0.002, 'history_policy' => 'all_available_eligible_history', 'formula' => 'H=round(sum(d*freq)/sum(freq))',
    ];
    file_put_contents($dir.'/rows.jsonl', $bytes);
    file_put_contents($dir.'/manifest.json', json_encode($source, JSON_THROW_ON_ERROR));
    DB::table('research_datasets')->where('dataset_id', $source['dataset_id'])->update(['manifest' => json_encode($source, JSON_THROW_ON_ERROR)]);

    return $source['dataset_id'];
}

function addAcceptanceCandle(CarbonImmutable $start, int $open, float $body): void
{
    $stamp = $start->getTimestampMs();
    $closed = $start->addDay()->getTimestampMs();
    $key = ['exchange' => 'kraken', 'symbol' => 'BTC/USD', 'period' => '1d', 'microtimestamp' => $stamp];
    Ticker::query()->create([...$key, 'payload' => json_encode(['open' => (string) $open, 'high' => (string) ($open + 1),
        'low' => (string) ($open - 1), 'close' => (string) $open, 'volume' => '1000'], JSON_THROW_ON_ERROR)]);
    DB::table('market_features')->insert([...$key, 'feature_id' => (string) Str::uuid7(),
        'available_at_ms' => $closed, 'version' => FeatureEngine::VERSION,
        'payload' => json_encode(['microtimestamp' => $stamp, 'available_at_ms' => $closed, 'version' => FeatureEngine::VERSION,
            'close' => $open, 'features' => ['candle.body' => $body]], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
}

function drainAcceptanceQueue(string $run, bool $interrupt): void
{
    $service = app(DistributedTournament::class);
    $queue = Queue::connection('database');
    if ($interrupt) {
        $service->dispatch(1);
        $lost = $queue->pop('tournament');
        // Lose the first delivery before its claim, then deliver both old tokens again.
        $raw = $lost->getRawBody();
        $lost->delete();
        test()->travel(DistributedTournament::QUEUED_LEASE + 1)->seconds();
        expect($service->recover())->toBe(1);
        test()->travel(61)->seconds();
        $service->dispatch(1);
        $retry = $queue->pop('tournament');
        $copy = $retry->getRawBody();
        $retry->fire();
        foreach ([$raw, $copy] as $message) {
            $queue->pushRaw($message, 'tournament');
            $queue->pop('tournament')->fire();
        }
        expect(DB::table('tournament_evaluation_steps')->where('run_id', $run)->where('status', 'completed')->count())->toBe(1);
    }
    for ($tick = 0; $tick < 16; $tick++) {
        $service->dispatch();
        while ($message = $queue->pop('tournament')) {
            $message->fire();
        }
        if ($service->progress($run)['phase'] === 'completed') {
            break;
        }
    }
    $steps = DB::table('tournament_evaluation_steps')->where('run_id', $run);
    expect($service->progress($run)['phase'])->toBe('completed')
        ->and($steps->count())->toBe(84)
        ->and((clone $steps)->where('status', 'completed')->where('attempts', 1)->count())->toBe(84)
        ->and((int) $steps->max('elapsed_ms'))->toBeLessThan(1000 * DistributedTournament::JOB_TIMEOUT)
        ->and((int) $steps->max('peak_memory_mib'))->toBeGreaterThan(0)->toBeLessThanOrEqual(512);
    expect(DB::table('tournament_evaluated_fits')->where('run_id', $run)->count())->toBe(8);
    // Promotion can wake the independent signal worker. Leave its job queued.
    test()->assertDatabaseMissing('jobs', ['queue' => 'tournament']);
    foreach (DB::table('jobs')->get(['queue', 'payload']) as $pending) {
        expect($pending->queue)->toBe(config('intelligence.signals.queue'))
            ->and(json_decode($pending->payload, true, flags: JSON_THROW_ON_ERROR)['displayName'])->toBe(RecordMarketSignal::class);
    }
    test()->assertDatabaseEmpty('failed_jobs');
}

function scoreAcceptancePairs(object $cycle, CarbonImmutable $saturday, array $features, array $labels): array
{
    $shadow = app(FairShadowSession::class);
    $id = $cycle->session_id;
    $manifest = $shadow->inspect($id)['manifest'];
    $truth = $maturity = [];
    foreach ([100, 100, 100, 105, 120, 120, 120] as $day => $price) {
        $open = $saturday->addDays($day);
        $at = $open->addDay();
        test()->travelTo($at->addSeconds(5));
        addAcceptanceCandle($open, $price, $features[$day] ?? 0.5);
        if ($day < 5) {
            expect($shadow->capture($id))->toBe(1);
            expect($shadow->capture($id))->toBe(0);
            $truth[$open->getTimestampMs()] = $labels[$day];
            $maturity[$open->getTimestampMs()] = $at->addDay()->getTimestampMs();
        }
    }

    // Publish known labels only after the prospective decisions and fill candles exist.
    $asOf = now()->getTimestampMs();
    app(AlgorithmicLabelSets::class)->publish('kraken', 'BTC/USD', '1d', $asOf, [
        'as_of_ms' => $asOf, 'action' => $manifest['action_label_analysis'], 'action_labels' => $truth, 'action_available_at_ms' => $maturity,
    ]);
    $shadow->score($id);
    $result = $shadow->inspect($id);
    expect($result['status'])->toBe('closed')
        ->and($result['counts']['paired'])->toBe(5)
        ->and($result['counts']['scored'])->toBe(5)
        ->and($result['paper']['marked_candles'])->toBe(5)
        ->and($result['complete_paired_evidence'])->toBeTrue();

    return $result;
}

function assertAcceptanceReplay(string $url, string $model, string $winner, int $decision): array
{
    test()->getJson($url.'/replay/models?model_exchange=kraken&period=1d')
        ->assertOk()->assertJsonPath('models.0.model_id', $model)->assertJsonPath('models.0.current', true);
    $input = ['source_exchange' => 'kraken', 'model_exchange' => 'kraken', 'model_id' => $model, 'family' => 'production',
        'period' => '1d', 'intelligence' => 'current', 'decision_at_ms' => $decision,
        'candles' => [[$decision - 172800000, '100', '101', '99', '100', '1000'], [$decision - 86400000, '100', '101', '99', '100', '1000']]];
    test()->postJson($url.'/replay/infer', $input)->assertOk()->assertJsonPath('api_version', 1)
        ->assertJsonPath('signal.model_id', $model)->assertJsonPath('signal.action', 'buy')
        ->assertJsonPath('signal.algorithm_diagnostics.action.algorithm', $winner)
        ->assertJsonPath('signal.algorithm_diagnostics.outcome.algorithm', 'weighted_knn')
        ->assertJsonMissingPath('signal.weekly_action_fit')->assertJsonPath('provenance.out_of_sample', false);
    test()->postJson($url.'/replay/infer', [...$input, 'intelligence' => 'historical'])->assertUnprocessable();

    return $input;
}

function assertAcceptancePaperFill(Market $market, MarketSubscription $subscription, string $url, string $incumbent): void
{
    $signal = app(SignalJournal::class)->record($market);
    expect($signal->reason)->toBe('supported')
        ->and($signal->payload['algorithm_diagnostics']['action']['algorithm'])->toBe('neural_network')
        ->and($signal->payload['algorithm_diagnostics']['outcome']['algorithm'])->toBe('weighted_knn');
    test()->getJson($url)->assertOk()->assertHeader('X-Trademinator-API-Version', '1')
        ->assertJsonPath('market.signal.id', $signal->getKey())
        ->assertJsonPath('market.signal.action', 'buy')
        ->assertJsonPath('market.signal.model_id', $incumbent)
        ->assertJsonPath('market.signal.is_current_model', true)
        ->assertJsonPath('market.signal.is_fresh', true);
    ClientMarketSetting::query()->create([
        'user_id' => $subscription->user_id, 'market_subscription_id' => $subscription->getKey(),
        'max_order_quote' => 100, 'max_position_quote' => null, 'reserve_quote' => 0, 'max_spread_bps' => 5,
        'max_taker_fee_bps' => 50, 'min_signal_confidence' => 0.6, 'block_conflicting_exposure' => true,
        'paper_initial_quote' => 1000, 'alert_on_signal_change' => false, 'alert_on_execution_failure' => false, 'digest_frequency' => 'off',
    ]);
    $paper = ['reported_at_ms' => now()->getTimestampMs(), 'best_bid' => 120, 'best_ask' => 120, 'taker_fee_bps' => 20];
    test()->postJson($url.'/paper', [...$paper, 'idempotency_key' => 'acceptance-paper-1'])
        ->assertOk()->assertJsonPath('reason', 'paper_fill')->assertJsonPath('event', 'executed')
        ->assertJsonPath('signal_id', $signal->getKey());
    test()->postJson($url.'/paper', [...$paper, 'idempotency_key' => 'acceptance-paper-2'])
        ->assertOk()->assertJsonPath('reason', 'signal_already_acted')->assertJsonPath('event', 'skipped');
    test()->assertDatabaseCount('market_signals', 1);
    test()->assertDatabaseEmpty('client_execution_reports');
}

it('serves a verified daily challenger through the Client and requires a fresh win for the former champion', function () {
    $start = CarbonImmutable::parse('2024-08-31 00:00:00 UTC');
    // The test checks the switch at 07:00 Toronto, before the 08:00 intake.
    $this->travelTo($start->addHours(12));
    $dataset = tournamentAcceptanceDataset(0, 8, [0.24, 0.55, 0.73]);
    $trainer = app(IntelligenceTrainer::class);
    $first = $trainer->train($dataset);
    expect($first['status'])->toBe('ready');
    $market = Market::query()->create(['exchange_id' => Exchange::query()->sole()->getKey(), 'symbol' => 'BTC/USD', 'tick_size' => '0.01']);
    MarketFeed::query()->create(['market_id' => $market->getKey(), 'selected_period' => '1d', 'status' => 'active']);
    $user = User::factory()->create();
    $subscription = MarketSubscription::query()->create(['user_id' => $user->getKey(), 'market_id' => $market->getKey(), 'active' => true]);
    $token = 'tmk_'.Str::random(43);
    ClientApiKey::query()->create(['user_id' => $user->getKey(), 'label' => 'acceptance', 'prefix' => substr($token, 0, 12), 'secret_hash' => hash('sha256', $token)]);
    $url = '/api/v1/client/markets/'.$subscription->getKey();
    $this->withToken($token);
    $store = app(ModelStore::class);
    $initial = $first['model_id'];
    addAcceptanceCandle($start->subDay(), 100, 0.5);
    foreach (['neural_network', 'weighted_knn'] as $week => $winner) {
        $saturday = $start->addWeeks($week);
        if ($week > 0) {
            $this->travelTo($saturday->addHours(12));
            $new = $trainer->train(tournamentAcceptanceDataset($week, 5, [0.20, 0.22, 0.73]));
            expect($new['action']['algorithmic']['algorithm'])->toBe('neural_network');
        }

        $this->travelTo($saturday->addHours(13));
        $weekly = app(WeeklyTournament::class);
        $weekly->tick(4);
        $query = DB::table('weekly_tournament_cycles')->where('week_start', $saturday->toDateString());
        $cycle = $query->sole();
        expect($cycle->state)->toBe('evaluating');
        drainAcceptanceQueue($cycle->run_id, $week === 0);
        $weekly->tick(4);
        $cycle = $query->sole();
        expect($cycle->state)->toBe('observing');

        // Week 1 rewards waiting for a later sale. In week 2 only KNN buys the dip.
        $result = $week === 0
            ? scoreAcceptancePairs($cycle, $saturday, [0.0, 0.70, 1.0, 0.5, 0.5], ['buy', 'hodl', 'sell', 'hodl', 'hodl'])
            : scoreAcceptancePairs($cycle, $saturday, [0.20, 1.0, 1.0, 0.5, 0.5, 0.5, 0.0], ['buy', 'sell', 'sell', 'hodl', 'hodl']);
        $accounts = $result['paper']['accounts'];
        expect($accounts['incumbent']['initial_quote'])->toBe('1000')
            ->and($accounts['challenger']['initial_quote'])->toBe('1000')
            ->and(bccomp($accounts['challenger']['realized_profit'], $accounts['incumbent']['realized_profit'], 24))->toBe(1);
        if ($week === 1) {
            // The refreshed Neural Network is still serving clients until the Saturday switch.
            assertAcceptancePaperFill($market, $subscription, $url, $cycle->incumbent_id);
            expect($accounts['incumbent']['sells'])->toBe(0)
                ->and($result['paired_metrics']['incumbent']['directional_precision'])->toEqual($result['paired_metrics']['challenger']['directional_precision']);
        }
        expect($result['manifest']['algorithm'])->toBe($winner)
            ->and($result['paper']['comparison']['leader'])->toBe('challenger')
            ->and($result['relative_quality']['quality_gate_passed'])->toBeTrue();
        $weekly->tick(4);
        expect($query->sole()->state)->toBe('qualified');
        $this->assertDatabaseHas('intelligence_heads', ['model_id' => $cycle->incumbent_id]);

        $this->travelTo($saturday->addWeek()->addHours(11));
        $weekly->tick(4);
        $weekly->tick(4);
        $live = $store->currentForPrediction('kraken', 'BTC/USD', '1d');
        expect($query->sole()->state)->toBe('activated')
            ->and($live['model_id'])->toBe($query->sole()->activated_id)->not->toBe($initial)
            ->and($live['weekly_action_fit']['sha256'])->toBe($result['manifest']['fit']['sha256'])
            ->and($live['action']['algorithmic']['algorithm'])->toBe($winner)
            ->and($live['outcome']['algorithmic']['algorithm'])->toBe('weighted_knn');
        $recordsBeforeReplay = DB::table('market_signals')->count();
        $input = assertAcceptanceReplay($url, $live['model_id'], $winner, $saturday->addWeek()->getTimestampMs());
        $this->assertDatabaseCount('market_signals', $recordsBeforeReplay);
    }

    // A still-fresh BUY from the former model must not be relabeled as current.
    $this->getJson($url)->assertOk()
        ->assertJsonPath('market.signal.model_id', $cycle->incumbent_id)
        ->assertJsonPath('market.signal.is_fresh', true)
        ->assertJsonPath('market.signal.is_current_model', false);

    $this->travel(2)->hours();
    file_put_contents($store->path($live['model_id']), 'corrupt test artifact');
    $this->postJson($url.'/replay/infer', $input)->assertConflict()
        ->assertJsonPath('reason', 'model_checksum_mismatch')->assertJsonMissingPath('signal');
    $weekly->monitor(4);
    expect($query->sole()->health)->toBe('artifact_check_failed');
    $this->assertDatabaseHas('intelligence_heads', ['model_id' => $live['model_id']]);
    $this->assertDatabaseCount('market_signals', 1);
    $this->assertDatabaseEmpty('client_execution_reports');
    $this->assertDatabaseCount('weekly_tournament_cycles', 2);
    $this->assertDatabaseCount('fair_shadow_sessions', 2);
    expect(DB::table('weekly_tournament_events')->where('state', 'activated')->count())->toBe(2);
})->skip(fn () => extension_loaded('tensor'), 'Native tensor deterministic fitting is not qualified.');
