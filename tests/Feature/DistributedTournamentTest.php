<?php

use App\Domain\Intelligence\ComparisonDigest;
use App\Domain\Intelligence\DistributedTournament;
use App\Domain\Intelligence\FairResearchTournament;
use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\OwnerTournamentReport;
use App\Domain\Intelligence\RelativePrimaryQuality;
use App\Domain\Intelligence\ResearchAlgorithmParameters;
use App\Domain\Intelligence\ResearchTournament;
use App\Domain\Intelligence\TournamentBalanceComparison;
use App\Domain\Intelligence\TournamentComparison;
use App\Domain\Intelligence\TournamentShadow;
use App\Domain\MarketData\MarketPurge;
use App\Domain\Operations\QueueCancellation;
use App\Domain\Operations\QueuePayload;
use App\Domain\Research\DatasetStore;
use App\Jobs\EvaluateTournamentStep;
use App\Jobs\PublishTournamentShadow;
use App\Jobs\RunTournamentShadow;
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
    $root = sys_get_temp_dir().'/trademinator-distributed-'.Str::uuid7();
    config(['research.path' => $root.'/research', 'intelligence.path' => $root.'/models', 'archive.root' => $root.'/archive', 'queue.default' => 'database']);
    Queue::fake();
    $this->travelTo('2024-01-01 04:05:00 UTC');
});

afterEach(function () {
    File::deleteDirectory(dirname(config('research.path')));
});

function distributedCohort(int $rows = 240): string
{
    $manifest = IntelligenceFixtures::snapshot($rows);

    return app(TournamentComparison::class)->freeze($manifest['dataset_id'], min(240, $rows));
}

function stepMessages(): array
{
    return Queue::pushed(EvaluateTournamentStep::class)->all();
}

function savedStep(string $id): object
{
    return DB::table('tournament_evaluation_steps')->where('step_id', $id)->first();
}

it('runs the same frozen evaluation through independent durable jobs and retains identical rankings and holdout evidence', function () {
    $hash = distributedCohort();
    $foreground = app(FairResearchTournament::class)->run($hash, 90, isolate: false);
    $service = app(DistributedTournament::class);
    $run = $service->start($hash);
    expect($service->start($hash))->toBe($run);
    expect(fn () => app(FairResearchTournament::class)->run($hash, 90, isolate: false))->toThrow(RuntimeException::class, 'already active');
    $this->assertDatabaseCount('tournament_evaluation_steps', 73);
    $this->assertDatabaseMissing('tournament_evaluation_steps', ['kind' => 'holdout']);
    expect($service->dispatch()['queued'])->toBe(12);
    expect($service->dispatch()['queued'])->toBe(12);
    expect($service->dispatch()['queued'])->toBe(0);
    $first = stepMessages()[0];
    expect($first->queue)->toBe('tournament')->and($first->timeout)->toBe(180);
    $offset = 0;
    for ($tick = 0; $tick < 20; $tick++) {
        $messages = stepMessages();
        foreach (array_slice($messages, $offset) as $message) {
            $message->handle($service);
            if ($message->stepId === $first->stepId) {
                $message->handle($service); // transport redelivery cannot repeat the fit
                expect(savedStep($message->stepId)->attempts)->toBe(1);
            }
        }
        $offset = count($messages);
        $phase = $service->progress($run)['phase'];
        if ($phase === 'completed') {
            break;
        }
        if ($phase === 'holdout') {
            $selection = DB::table('tournament_evaluation_steps')->where('run_id', $run)->where('kind', 'select')->first();
            expect($selection->status)->toBe('completed')->and(hash('sha256', $selection->result))->toBe($selection->result_sha256);
            $selected = json_decode($selection->result, true, flags: JSON_THROW_ON_ERROR);
            foreach (DB::table('tournament_evaluation_steps')->where('run_id', $run)->where('kind', 'holdout')->get() as $step) {
                expect($step->variant_id)->toBe($selected[$step->target]['candidates'][$step->algorithm]['selected_variant']);
            }
        }
        $service->dispatch();
    }
    $progress = $service->progress($run);
    expect($progress['phase'])->toBe('completed');
    $this->assertDatabaseCount('tournament_evaluation_steps', 84);
    $this->assertDatabaseCount('intelligence_tournament_runs', 2);
    $stored = DB::table('intelligence_tournament_runs')->where('run_id', $run)->first();
    expect(hash('sha256', $stored->report))->toBe($stored->report_sha256);
    $report = json_decode($stored->report, true, flags: JSON_THROW_ON_ERROR);
    $manifest = json_decode($stored->manifest, true, flags: JSON_THROW_ON_ERROR);
    expect($manifest['distributed_policy']['version'])->toBe(TournamentBalanceComparison::DISTRIBUTED)
        ->and($manifest['selection_policy'])->toBe(TournamentBalanceComparison::SELECTION);
    foreach (['outcome', 'action'] as $target) {
        $a = $foreground['tasks'][$target];
        $b = $report['tasks'][$target];
        expect($b['complete_evaluation'])->toBeTrue()
            ->and($b['validation_rank'])->toBe($a['validation_rank'])
            ->and($b['research_leader'])->toBe($a['research_leader'])
            ->and($b['relative_holdout'] ?? null)->toEqual($a['relative_holdout'] ?? null)
            ->and($b['balance_policy'] ?? null)->toEqual($a['balance_policy'] ?? null)
            ->and($b['production_eligible'])->toBeFalse();
        foreach ($a['candidates'] as $algorithm => $candidate) {
            expect($b['candidates'][$algorithm]['selected_variant'])->toBe($candidate['selected_variant'])
                ->and($b['candidates'][$algorithm]['holdout']['observations_sha256'])->toBe($candidate['holdout']['observations_sha256']);
        }
    }
    expect(savedStep($first->stepId)->attempt_history)->not->toBeNull();
    $this->assertDatabaseEmpty('intelligence_tournaments');
    $this->assertDatabaseEmpty('intelligence_heads');
    $this->assertDatabaseEmpty('market_signals');
    $this->assertDatabaseEmpty('tournament_shadow_models');
    $this->artisan('trademinator:tournament-run', ['run' => $run, '--steps' => true])->expectsOutputToContain('distributed_progress')->assertSuccessful();
    expect($service->progress($run, true)['step_details'])->toHaveCount(84);
})->skip(fn () => extension_loaded('tensor'), 'Native tensor deterministic fitting is not qualified.');

it('recovers lost queued and running reservations and fences every obsolete token', function () {
    $service = app(DistributedTournament::class);
    $run = $service->start(distributedCohort());
    $service->dispatch(1);
    $first = stepMessages()[0];
    expect($service->claim($run, $first->stepId, $first->leaseToken))->not->toBeNull();
    expect($service->claim($run, $first->stepId, $first->leaseToken))->toBeNull();
    $this->travel(DistributedTournament::RUNNING_LEASE + 1)->seconds();
    expect($service->recover())->toBe(1);
    expect(savedStep($first->stepId)->status)->toBe('pending');
    $this->travel(61)->seconds();
    $service->dispatch(1);
    $second = stepMessages()[1];
    expect($second->stepId)->toBe($first->stepId)->and($second->leaseToken)->not->toBe($first->leaseToken);
    expect($service->retry($run, $first->stepId, $first->leaseToken, 'old callback'))->toBeFalse();
    expect($service->cancel($run, $first->stepId, $first->leaseToken))->toBeFalse();
    expect($service->claim($run, $second->stepId, $second->leaseToken))->not->toBeNull();
    $this->travel(DistributedTournament::RUNNING_LEASE + 1)->seconds();
    expect($service->recover())->toBe(1);
    $step = savedStep($first->stepId);
    expect($step->status)->toBe('failed')->and($step->attempts)->toBe(2)
        ->and(json_decode($step->result, true)['status'])->toBe('unavailable')
        ->and(json_decode($step->attempt_history, true))->toHaveCount(2);
    $service->dispatch(1);
    $queued = stepMessages()[2];
    $this->travel(DistributedTournament::QUEUED_LEASE + 1)->seconds();
    expect($service->recover())->toBe(1);
    expect($service->claim($run, $queued->stepId, $queued->leaseToken))->toBeNull();
    expect(savedStep($queued->stepId)->attempts)->toBe(0);
    $this->assertDatabaseHas('intelligence_tournament_runs', ['run_id' => $run, 'status' => 'running']);
});

it('cancels durable work using the current queue payload and preserves completed results', function () {
    $service = app(DistributedTournament::class);
    $run = $service->start(distributedCohort());
    $service->dispatch(2);
    [$done, $pending] = stepMessages();
    $done->handle($service);
    $saved = savedStep($done->stepId)->result_sha256;
    $payload = app(QueuePayload::class);
    $row = $payload->read(json_encode(['data' => ['commandName' => EvaluateTournamentStep::class], 'queue_context' => $payload->metadata($pending, now()->timestamp)]));
    expect($row['can_cancel'])->toBeTrue()->and($row['_properties']['runId'])->toBe($run);
    $cleanup = new class($payload) extends QueueCancellation
    {
        public function cancelRow(array $row): void
        {
            $this->cleanup($row);
        }
    };
    $cleanup->cancelRow($row);
    $pending->handle($service);
    expect($service->progress($run)['phase'])->toBe('cancelled');
    expect(savedStep($done->stepId)->result_sha256)->toBe($saved);
    expect($service->dispatch()['queued'])->toBe(0);
    $this->assertDatabaseHas('intelligence_tournament_runs', ['run_id' => $run, 'status' => 'cancelled']);
    $this->assertDatabaseMissing('tournament_evaluation_steps', ['run_id' => $run, 'status' => 'running']);
});

it('uses subscriber priority and aging for bounded dispatch without requiring effort grades', function () {
    $service = app(DistributedTournament::class);
    $low = $service->start(distributedCohort());
    $source = IntelligenceFixtures::snapshot(240);
    $path = app(DatasetStore::class)->directory($source['dataset_id']);
    $source['symbol'] = 'ETH/USD';
    file_put_contents($path.'/manifest.json', json_encode($source, JSON_THROW_ON_ERROR));
    DB::table('research_datasets')->where('dataset_id', $source['dataset_id'])->update(['manifest' => json_encode($source, JSON_THROW_ON_ERROR)]);
    $exchange = Exchange::query()->create(['class' => 'kraken', 'name' => 'Kraken', 'config' => '{}']);
    $market = Market::query()->create(['exchange_id' => $exchange->getKey(), 'symbol' => 'ETH/USD', 'tick_size' => '0.01']);
    MarketFeed::query()->create(['market_id' => $market->getKey(), 'selected_period' => '1m', 'status' => 'active']);
    $user = User::factory()->create();
    MarketSubscription::query()->create(['user_id' => $user->getKey(), 'market_id' => $market->getKey(), 'active' => true]);
    $high = $service->start(app(TournamentComparison::class)->freeze($source['dataset_id'], 240));
    $service->dispatch(1);
    expect(stepMessages()[0]->runId)->toBe($high);
    DB::table('tournament_distributed_runs')->where('run_id', $low)->update(['requested_at' => now()->timestamp - 100000]);
    $service->dispatch(1);
    expect(stepMessages()[1]->runId)->toBe($low);
});

it('includes distributed records in market purge and makes late jobs harmless', function () {
    $service = app(DistributedTournament::class);
    $run = $service->start(distributedCohort());
    $service->dispatch(1);
    $job = stepMessages()[0];
    $purge = app(MarketPurge::class);
    $plan = $purge->plan('kraken', 'BTC/USD');
    expect($plan['counts']['tournament_distributed_runs'])->toBe(1)
        ->and($plan['counts']['tournament_evaluation_steps'])->toBe(73);
    $purge->applyDatabase($plan);
    $job->handle($service);
    $this->assertDatabaseEmpty('tournament_evaluation_steps');
    $this->assertDatabaseEmpty('tournament_distributed_runs');
    $this->assertDatabaseEmpty('intelligence_tournament_runs');
});

it('queues legacy publication once instead of fitting in the scheduler', function () {
    $source = IntelligenceFixtures::snapshot(120);
    $id = $source['dataset_id'];
    DB::table('intelligence_tournaments')->insert([
        'dataset_id' => $id, 'market_key' => ModelStore::marketKey('kraken', 'BTC/USD', '1m'),
        'report' => json_encode(['version' => ResearchTournament::VERSION, 'tasks' => [
            'action' => ['research_leader' => 'weighted_knn', 'candidates' => ['weighted_knn' => ['eligible' => true]]],
        ]], JSON_THROW_ON_ERROR),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->artisan('trademinator:shadow', ['mode' => 'publish', '--dataset' => $id])->assertSuccessful();
    $this->artisan('trademinator:shadow', ['mode' => 'publish', '--dataset' => $id])->assertSuccessful();
    Queue::assertPushed(PublishTournamentShadow::class, 1);
    $this->assertDatabaseEmpty('tournament_shadow_models');
    $job = Queue::pushed(PublishTournamentShadow::class)->first();
    $job->handle(app(TournamentShadow::class));
    $job->handle(app(TournamentShadow::class));
    $this->assertDatabaseCount('tournament_shadow_models', 1);
    $this->artisan('trademinator:shadow', ['mode' => 'predict', '--dataset' => $id])->assertSuccessful();
    $this->artisan('trademinator:shadow', ['mode' => 'predict', '--dataset' => $id])->assertSuccessful();
    $this->artisan('trademinator:shadow', ['mode' => 'score', '--dataset' => $id])->assertSuccessful();
    $this->artisan('trademinator:shadow', ['mode' => 'score', '--dataset' => $id])->assertSuccessful();
    Queue::assertPushed(RunTournamentShadow::class, 2);
    $old = (new ReflectionClass(RunTournamentShadow::class))->newInstanceWithoutConstructor();
    $old->__unserialize(['modelId' => DB::table('tournament_shadow_models')->value('shadow_model_id'), 'mode' => 'predict']);
    expect($old->dispatchLockOwner)->toBeNull();
    $old->handle(app(TournamentShadow::class));
    $this->assertDatabaseEmpty('intelligence_heads');
});

it('rejects synchronous dispatch and allows only an explicit bounded cohort or eligible request', function () {
    $hash = distributedCohort();
    config(['queue.default' => 'sync']);
    $this->artisan('trademinator:tournament-dispatch', ['cohort' => $hash])->assertFailed();
    config(['queue.default' => 'database']);
    $this->artisan('trademinator:tournament-dispatch')->assertFailed();
    $this->artisan('trademinator:tournament-dispatch', ['cohort' => $hash, '--eligible' => true])->assertFailed();
    $this->artisan('trademinator:tournament-dispatch', ['cohort' => $hash, '--dry-run' => true])->assertFailed();
    $this->assertDatabaseEmpty('tournament_distributed_runs');
    Queue::assertNothingPushed();
    $this->artisan('trademinator:tournament-dispatch', ['cohort' => $hash])->assertSuccessful();
    Queue::assertPushed(EvaluateTournamentStep::class, 12);
    $this->assertDatabaseCount('tournament_distributed_runs', 1);
    $this->assertDatabaseEmpty('intelligence_tournaments');
});

function configureDistributedTraining(): void
{
    config([
        'intelligence.knn.min_train_size' => 36, 'intelligence.knn.test_size' => 12,
        'intelligence.knn.min_validation_rows' => 5, 'intelligence.knn.min_directional_predictions' => 1,
        'intelligence.patterns.enabled' => false, 'intelligence.horizon' => 2, 'intelligence.lookback' => 3,
        'intelligence.min_horizon_distance_observations' => 1, 'lead_lag.enabled' => false,
        'human_training.enabled' => false,
    ]);
}

it('checks purged Action training rows, distinct labels and every test period before scheduling', function () {
    $source = IntelligenceFixtures::snapshot();
    $cohort = app(TournamentComparison::class)->prepare($source['dataset_id'], 240);
    IntelligenceFixtures::balanceMarket($cohort['rows']);
    $service = app(TournamentBalanceComparison::class);
    $task = $cohort['targets']['action'];

    $cohort['targets']['action']['folds'] = array_slice($task['folds'], 0, 2);
    expect($service->preflight($cohort)['reason'])->toContain('needs 3 validation folds');
    $cohort['targets']['action'] = $task;
    $cohort['targets']['action']['folds'][0]['train'] = array_slice($task['folds'][0]['train'], 0, 19);
    expect($service->preflight($cohort)['reason'])->toContain('Action fold 1 has 19 training rows, need 20');
    $cohort['targets']['action']['folds'][0]['train'] = array_slice($task['folds'][0]['train'], 0, 20);
    $cohort['targets']['action']['folds'][2]['test'] = array_slice($task['folds'][2]['test'], 0, 4);
    expect($service->preflight($cohort)['reason'])->toContain('Action fold 3 has 4 test rows, need 5');
    $cohort['targets']['action'] = $task;
    $cohort['targets']['action']['holdout']['test'] = [];
    expect($service->preflight($cohort)['reason'])->toContain('Action holdout has 0 test rows');
    $cohort['targets']['action'] = $task;
    foreach ($task['folds'][0]['train'] as $index) {
        $cohort['rows'][$index]['action'] = 'hodl';
    }
    expect($service->preflight($cohort)['reason'])->toContain('fewer than two distinct training labels');
    Queue::assertNothingPushed();
});

it('requires market rules and complete replay candles including the holdout without starting an unusable run', function () {
    $source = IntelligenceFixtures::snapshot();
    $attempt = app(DistributedTournament::class)->requestEligible($source['dataset_id'], 240, false);
    expect($attempt['reason'])->toBe('market_rules_unavailable');
    $this->assertDatabaseEmpty('tournament_comparison_cohorts');
    $this->assertDatabaseEmpty('intelligence_tournament_runs');
    $this->assertDatabaseEmpty('tournament_evaluation_steps');
    Queue::assertNothingPushed();

    $cohort = app(TournamentComparison::class)->prepare($source['dataset_id'], 240);
    IntelligenceFixtures::balanceMarket($cohort['rows']);
    $service = app(TournamentBalanceComparison::class);
    $cohort['targets']['outcome']['folds'] = [];
    expect($service->preflight($cohort)['balance']['windows'])->toHaveCount(4);
    $cohort['history_as_of_ms'] = $cohort['targets']['action']['holdout']['test_until_ms'];
    expect($service->preflight($cohort)['reason'])->toContain('Action holdout has missing or unverified execution candles');
    $cohort['targets']['action']['holdout']['test_from_ms'] = $cohort['targets']['action']['folds'][2]['test_until_ms'];
    expect($service->preflight($cohort)['reason'])->toContain('Action fold 3 has missing or unverified execution candles');
});

it('explains incomplete trading rules even when a preview also lacks history', function (array $overrides, string $reason) {
    $source = IntelligenceFixtures::snapshot();
    $cohort = app(TournamentComparison::class)->prepare($source['dataset_id'], 240);
    IntelligenceFixtures::balanceMarket($cohort['rows'], $overrides);
    $service = app(TournamentBalanceComparison::class);
    expect($service->preflight($cohort)['reason'])->toContain($reason)
        ->and($service->freeze($cohort)['reason'])->toBe('market_rules_unavailable');
    $cohort['targets']['action']['folds'][0]['train'] = [];
    expect($service->preflight($cohort, preview: true)['reason'])->toContain('0 training rows', $reason);
    $this->assertDatabaseEmpty('tournament_comparison_cohorts');
    Queue::assertNothingPushed();
})->with([
    'unknown fee currency' => [['feeSide' => null], 'fee_side'],
    'unknown quote minimum' => [['limits' => ['cost' => ['min' => null]]], 'min_cost'],
    'missing maker rate' => [['maker' => null], 'percentage fee rates'],
]);

it('labels the research fee assumption in the preview, dispatch and frozen results without expanding Client permissions', function () {
    configureDistributedTraining();
    $rows = [];
    IntelligenceFixtures::balanceMarket($rows, ['feeSide' => null], 'bitso', 'BAR/USD');
    $source = IntelligenceFixtures::snapshot(symbol: 'BAR/USD', exchange: 'bitso');
    $model = app(IntelligenceTrainer::class)->train($source['dataset_id']);
    expect($model['status'])->toBe('ready');
    $exchange = Exchange::query()->where('class', 'bitso')->sole();
    $market = Market::query()->create(['exchange_id' => $exchange->getKey(), 'symbol' => 'BAR/USD', 'tick_size' => '0.01']);
    MarketFeed::query()->create(['market_id' => $market->getKey(), 'selected_period' => '1m', 'status' => 'active']);
    MarketSubscription::query()->create(['user_id' => User::factory()->create()->getKey(), 'market_id' => $market->getKey(), 'active' => true]);
    $this->artisan('trademinator:tournament-dispatch', ['--eligible' => true, '--dry-run' => true])
        ->expectsOutputToContain('Ready: bitso BAR/USD')->expectsOutputToContain('Research assumption for bitso BAR/USD')->assertSuccessful();
    $this->assertDatabaseEmpty('intelligence_tournament_runs');
    Queue::assertNothingPushed();
    $this->artisan('trademinator:tournament-dispatch', ['--eligible' => true])
        ->expectsOutputToContain('Research assumption for bitso BAR/USD')->assertSuccessful();
    $run = DB::table('intelligence_tournament_runs')->sole();
    $policy = json_decode($run->manifest, true, flags: JSON_THROW_ON_ERROR)['thresholds']['action']['balance'];
    expect($policy['rules']['fee_side'])->toBe('get')
        ->and($policy['rules']['fee_side_basis'])->toBe('bitso_received_asset_assumption')
        ->and(config('exchange_fees.spot_fee_conventions.bitso.symbols'))->not->toContain('BAR/USD');
    $this->artisan('trademinator:tournament-dispatch', ['cohort' => $run->cohort_sha256])
        ->expectsOutputToContain('asset received')->assertSuccessful();
    $this->assertDatabaseCount('intelligence_tournament_runs', 1);
    $this->view('owner.tournaments.balances', [
        'task' => ['balance_policy' => $policy, 'validation_rank' => []], 'fmt' => OwnerTournamentReport::class,
    ])->assertSee('Research assumption')->assertSee('asset received');
});

it('resolves only scoped research fallbacks and preserves published market limits', function (string $venue, string $symbol, array $book,
    string $side, string $amount, ?string $cost, int $assumptions) {
    $snapshot = IntelligenceFixtures::snapshot(symbol: $symbol, exchange: $venue);
    $cohort = app(TournamentComparison::class)->prepare($snapshot['dataset_id'], 240);
    IntelligenceFixtures::balanceMarket($cohort['rows'], $book + ['feeSide' => null], $venue, $symbol);
    $check = app(TournamentBalanceComparison::class)->preflight($cohort);
    expect($check)->toHaveKey('balance');
    $rules = $check['balance']['rules'];
    expect($rules['fee_side'])->toBe($side)
        ->and(bccomp($rules['min_amount'], $amount, 24))->toBe(0)
        ->and($rules['assumptions'])->toHaveCount($assumptions);
    if ($cost === null) {
        expect($rules['min_cost'])->toBeNull()->and($rules['minimum_policy'])->toBe($symbol === 'SOL/CAD' ? TournamentBalanceComparison::NDAX_DERIVED_CAD : TournamentBalanceComparison::NDAX_BASE_AT_LIMIT)
            ->and($rules['quote_step'])->toBe('0.00000001')
            ->and($rules['assumptions'][0])->toContain($amount.' '.explode('/', $symbol)[0], '0.00000001 CAD');
    } else {
        expect(bccomp($rules['min_cost'], $cost, 24))->toBe(0);
    }
    if ($venue === 'cryptocom') {
        expect($rules['minimum_policy'])->toBe(TournamentBalanceComparison::CRYPTOCOM_USD)
            ->and(bccomp($rules['fee'], '0.005', 24))->toBe(0);
    }
})->with([
    'documented BTC/MXN examples' => ['bitso', 'BTC/MXN', [], 'get', '0.0001', '1', 0],
    'Bitso published fee side wins' => ['bitso', 'BAR/USD', ['feeSide' => 'quote'], 'quote', '0.0001', '1', 0],
    'derived CAD minimum' => ['ndax', 'SOL/CAD', ['precision' => ['quote' => 1.0e-8],
        'limits' => ['amount' => ['min' => 0.01], 'cost' => ['min' => null]]], 'quote', '0.01', null, 1],
    'BTC converts the BTC minimum' => ['ndax', 'BTC/CAD', ['precision' => ['quote' => 1.0e-8],
        'limits' => ['amount' => ['min' => 0.0001], 'cost' => ['min' => null]]], 'quote', '0.0001', null, 1],
    'ETH converts the ETH minimum' => ['ndax', 'ETH/CAD', ['precision' => ['quote' => 1.0e-8],
        'limits' => ['amount' => ['min' => 0.003], 'cost' => ['min' => null]]], 'quote', '0.003', null, 1],
    'XRP converts the XRP minimum' => ['ndax', 'XRP/CAD', ['precision' => ['quote' => 1.0e-8],
        'limits' => ['amount' => ['min' => 2], 'cost' => ['min' => null]]], 'quote', '2.0', null, 1],
    'explicit BTC minimum wins' => ['ndax', 'BTC/CAD', ['limits' => ['cost' => ['min' => 8]]], 'quote', '0.0001', '8', 0],
    'explicit zero ETH minimum wins' => ['ndax', 'ETH/CAD', ['limits' => ['cost' => ['min' => 0]]], 'quote', '0.0001', '0', 0],
    'published CAD minimum wins' => ['ndax', 'SOL/CAD', ['limits' => ['cost' => ['min' => 7]]], 'quote', '0.0001', '7', 0],
    'explicit zero is known' => ['ndax', 'SOL/CAD', ['limits' => ['cost' => ['min' => 0]]], 'quote', '0.0001', '0', 0],
    'Crypto.com USD rule' => ['cryptocom', 'ETH/USD', ['precision' => ['amount' => 0.0001],
        'limits' => ['amount' => ['min' => null], 'cost' => ['min' => null]]], 'get', '0.0001', '1', 1],
    'Crypto.com quantity tick and USD floor' => ['cryptocom', 'XRP/USD', ['precision' => ['amount' => 0.1],
        'limits' => ['amount' => ['min' => 0], 'cost' => ['min' => 0.5]]], 'get', '0.1', '1', 1],
    'Crypto.com stricter CCXT limits win' => ['cryptocom', 'ETH/USD', ['limits' => ['amount' => ['min' => 0.2], 'cost' => ['min' => 8]]], 'get', '0.2', '8', 1],
]);

it('never turns invalid or unsupported market data into an assumed rule', function (string $venue, string $symbol, array $book, string $missing) {
    $snapshot = IntelligenceFixtures::snapshot(symbol: $symbol, exchange: $venue);
    $cohort = app(TournamentComparison::class)->prepare($snapshot['dataset_id'], 240);
    IntelligenceFixtures::balanceMarket($cohort['rows'], $book, $venue, $symbol);
    $check = app(TournamentBalanceComparison::class)->preflight($cohort);
    expect($check['reason'])->toContain($missing);
})->with([
    ['ndax', 'BTC/CAD', ['limits' => ['cost' => ['min' => null]]], 'quote_step'],
    ['ndax', 'XRP/CAD', ['limits' => ['cost' => ['min' => -1]]], 'min_cost'],
    ['ndax', 'DOGE/CAD', ['precision' => ['quote' => 1.0e-8], 'limits' => ['cost' => ['min' => null]]], 'min_cost'],
    ['ndax', 'SOL/CAD', ['limits' => ['cost' => ['min' => null]]], 'quote_step'],
    ['ndax', 'SOL/CAD', ['limits' => ['cost' => ['min' => -1]]], 'min_cost'],
    ['ndax', 'SOL/CAD', ['limits' => ['cost' => ['min' => null], 'amount' => ['min' => 0]]], 'min_cost'],
    ['cryptocom', 'ETH/BTC', ['limits' => ['cost' => ['min' => null]]], 'min_cost'],
    ['cryptocom', 'ETH/USD', ['limits' => ['amount' => ['min' => 'broken']]], 'min_amount'],
    ['cryptocom', 'ETH/USD', ['precision' => ['amount' => null]], 'amount_step'],
    ['bitso', 'BAR/USD', ['feeSide' => 'unknown'], 'fee_side'],
    ['bitso', 'BAR/USD', ['feeSide' => null, 'percentage' => false], 'percentage'],
]);

it('previews eligible markets without persisting work and fills the limit past a higher priority daily market', function () {
    configureDistributedTraining();
    $rows = [];
    IntelligenceFixtures::balanceMarket($rows);
    $exchange = Exchange::query()->where('class', 'kraken')->sole();
    $dailyStart = IntelligenceFixtures::START - 113 * 86_400_000;
    foreach ([['ETH/USD', '1d', 2, $dailyStart], ['BTC/USD', '1m', 1, IntelligenceFixtures::START]] as [$symbol, $period, $subscribers, $start]) {
        $source = IntelligenceFixtures::snapshot(count: $period === '1d' ? 110 : 240, period: $period, symbol: $symbol, start: $start);
        $model = app(IntelligenceTrainer::class)->train($source['dataset_id']);
        expect($model['status'])->toBe('ready');
        $market = Market::query()->create(['exchange_id' => $exchange->getKey(), 'symbol' => $symbol, 'tick_size' => '0.01']);
        MarketFeed::query()->create(['market_id' => $market->getKey(), 'selected_period' => $period, 'status' => 'active']);
        foreach (User::factory()->count($subscribers)->create() as $user) {
            MarketSubscription::query()->create(['user_id' => $user->getKey(), 'market_id' => $market->getKey(), 'active' => true]);
        }
    }
    $options = ['--eligible' => true, '--limit' => 1];
    $this->artisan('trademinator:tournament-dispatch', $options + ['--dry-run' => true])
        ->expectsOutputToContain('Skipped kraken ETH/USD 1d (Action fold 1')
        ->expectsOutputToContain('Ready: kraken BTC/USD 1m')
        ->expectsOutputToContain('1 ready, 1 skipped, 0 errors')->assertSuccessful();
    $this->assertDatabaseEmpty('tournament_comparison_cohorts');
    $this->assertDatabaseEmpty('intelligence_tournament_runs');
    $this->assertDatabaseEmpty('tournament_distributed_runs');
    $this->assertDatabaseEmpty('tournament_evaluation_steps');
    Queue::assertNothingPushed();

    $this->artisan('trademinator:tournament-dispatch', $options)
        ->expectsOutputToContain('Skipped kraken ETH/USD 1d')->assertSuccessful();
    $this->assertDatabaseCount('tournament_comparison_cohorts', 1);
    $this->assertDatabaseCount('tournament_distributed_runs', 1);
    $this->assertDatabaseHas('intelligence_tournament_runs', ['dataset_id' => $source['dataset_id'], 'status' => 'running']);
    Queue::assertPushed(EvaluateTournamentStep::class, 12);

    $this->artisan('trademinator:tournament-dispatch', $options + ['--dry-run' => true])
        ->expectsOutputToContain('0 ready, 1 skipped, 0 errors')->assertSuccessful();
    Queue::assertPushed(EvaluateTournamentStep::class, 12);
});

it('starts only subscribed ready selected-period heads with present source artifacts when eligible dispatch is requested', function () {
    configureDistributedTraining();
    $source = IntelligenceFixtures::snapshot(240);
    $model = app(IntelligenceTrainer::class)->train($source['dataset_id']);
    expect($model['status'])->toBe('ready');
    $exchange = Exchange::query()->create(['class' => 'kraken', 'name' => 'Kraken', 'config' => '{}']);
    $market = Market::query()->create(['exchange_id' => $exchange->getKey(), 'symbol' => 'BTC/USD', 'tick_size' => '0.01']);
    $feed = MarketFeed::query()->create(['market_id' => $market->getKey(), 'selected_period' => '1m', 'status' => 'active']);
    $user = User::factory()->create(['suspended_at' => now()]);
    MarketSubscription::query()->create(['user_id' => $user->getKey(), 'market_id' => $market->getKey(), 'active' => true]);
    $this->artisan('trademinator:tournament-dispatch', ['--eligible' => true])->assertSuccessful();
    $this->assertDatabaseEmpty('tournament_distributed_runs');
    $user->forceFill(['suspended_at' => null])->save();
    $feed->forceFill(['selected_period' => '5m'])->save();
    $this->artisan('trademinator:tournament-dispatch', ['--eligible' => true])->assertSuccessful();
    $this->assertDatabaseEmpty('tournament_distributed_runs');
    $feed->forceFill(['selected_period' => '1m'])->save();
    $rows = [];
    IntelligenceFixtures::balanceMarket($rows);
    $this->artisan('trademinator:tournament-dispatch', ['--eligible' => true, '--max-rows' => 120, '--limit' => 1])->assertSuccessful();
    $this->assertDatabaseCount('tournament_distributed_runs', 1);
    $this->assertDatabaseHas('intelligence_tournament_runs', ['dataset_id' => $source['dataset_id'], 'status' => 'running']);
    $this->assertDatabaseCount('intelligence_heads', 1);

    // Completed profit research is idempotent for this head. A historical
    // precision-only result for the same dataset still needs a profit run.
    $run = DB::table('intelligence_tournament_runs')->where('dataset_id', $source['dataset_id'])->sole();
    DB::table('tournament_evaluation_steps')->where('run_id', $run->run_id)->update(['status' => 'completed']);
    DB::table('tournament_distributed_runs')->where('run_id', $run->run_id)->update(['phase' => 'completed', 'active_market_key' => null]);
    DB::table('intelligence_tournament_runs')->where('run_id', $run->run_id)->update(['status' => 'completed']);
    $this->artisan('trademinator:tournament-dispatch', ['--eligible' => true])->assertSuccessful();
    $this->assertDatabaseCount('tournament_distributed_runs', 1);

    $manifest = json_decode($run->manifest, true, flags: JSON_THROW_ON_ERROR);
    $balance = $manifest['thresholds']['action']['balance'];
    expect($balance['status'])->toBe('ready')->and($balance['windows'])->toHaveCount(4)
        ->and($manifest['training_policy'])->toBe(TournamentComparison::TRAINING_POLICY);
    $legacyProfit = $manifest;
    $legacyProfit['thresholds']['action']['balance']['version'] = TournamentBalanceComparison::PREVIOUS_VERSION;
    unset($legacyProfit['thresholds']['action']['balance']['profit']);
    $differentRevision = $manifest;
    $differentRevision['thresholds']['action']['balance']['profit']['package']['reference'] = str_repeat('f', 40);
    foreach ([$legacyProfit, $differentRevision] as $historicalManifest) {
        $bytes = ComparisonDigest::encode($historicalManifest);
        DB::table('intelligence_tournament_runs')->where('run_id', $run->run_id)->update([
            'manifest' => $bytes, 'manifest_sha256' => hash('sha256', $bytes),
        ]);
        $this->artisan('trademinator:tournament-dispatch', ['--eligible' => true, '--dry-run' => true])
            ->expectsOutputToContain('Ready: kraken BTC/USD 1m')->assertSuccessful();
        $this->assertDatabaseCount('tournament_distributed_runs', 1);
    }
    $shortHistory = $manifest;
    unset($shortHistory['training_policy'], $shortHistory['comparison_version']);
    $bytes = ComparisonDigest::encode($shortHistory);
    DB::table('intelligence_tournament_runs')->where('run_id', $run->run_id)->update([
        'manifest' => $bytes, 'manifest_sha256' => hash('sha256', $bytes),
    ]);
    $this->artisan('trademinator:tournament-dispatch', ['--eligible' => true, '--dry-run' => true])
        ->expectsOutputToContain('Ready: kraken BTC/USD 1m')->assertSuccessful();
    foreach ([['status' => 'unavailable', 'reason' => 'market_rules_unavailable'],
        ['status' => 'ready', 'missing' => ['fold' => 'missing_or_unverified_candles']]] as $unusable) {
        $manifest['thresholds']['action']['balance'] = $unusable;
        $bytes = ComparisonDigest::encode($manifest);
        DB::table('intelligence_tournament_runs')->where('run_id', $run->run_id)->update([
            'manifest' => $bytes, 'manifest_sha256' => hash('sha256', $bytes),
        ]);
        $this->artisan('trademinator:tournament-dispatch', ['--eligible' => true, '--dry-run' => true])
            ->expectsOutputToContain('Ready: kraken BTC/USD 1m')->assertSuccessful();
        $this->assertDatabaseCount('tournament_distributed_runs', 1);
    }
    $manifest['selection_policy'] = RelativePrimaryQuality::SELECTION_POLICY;
    $manifest['distributed_policy']['version'] = 'durable-steps-relative-v2';
    unset($manifest['thresholds']['action']['balance']);
    $bytes = ComparisonDigest::encode($manifest);
    DB::table('intelligence_tournament_runs')->where('run_id', $run->run_id)->update([
        'manifest' => $bytes, 'manifest_sha256' => hash('sha256', $bytes),
    ]);
    $this->artisan('trademinator:tournament-dispatch', ['--eligible' => true])->assertSuccessful();
    $this->assertDatabaseCount('tournament_distributed_runs', 2);
    $this->assertDatabaseHas('intelligence_tournament_runs', ['dataset_id' => $source['dataset_id'], 'status' => 'running']);
});

it('preserves incomplete evaluation and refuses a champion when a required fold exhausts retries', function () {
    $service = app(DistributedTournament::class);
    $run = $service->start(distributedCohort());
    $service->dispatch(1);
    $first = stepMessages()[0];
    $step = $service->claim($run, $first->stepId, $first->leaseToken);
    $target = $step->target;
    $service->retry($run, $first->stepId, $first->leaseToken, 'candidate_timeout');
    $this->travel(61)->seconds();
    $service->dispatch(1);
    $second = stepMessages()[1];
    expect($second->stepId)->toBe($first->stepId);
    $service->claim($run, $second->stepId, $second->leaseToken);
    $service->retry($run, $second->stepId, $second->leaseToken, 'candidate_timeout');
    $offset = 2;
    for ($tick = 0; $tick < 20; $tick++) {
        $service->dispatch();
        $messages = stepMessages();
        foreach (array_slice($messages, $offset) as $message) {
            $message->handle($service);
        }
        $offset = count($messages);
        if ($service->progress($run)['phase'] === 'completed') {
            break;
        }
    }
    expect($service->progress($run)['phase'])->toBe('completed');
    $report = json_decode(DB::table('intelligence_tournament_runs')->where('run_id', $run)->value('report'), true, flags: JSON_THROW_ON_ERROR);
    expect($report['tasks'][$target]['complete_search'])->toBeFalse()
        ->and($report['tasks'][$target]['research_leader'])->toBeNull()
        ->and($report['tasks'][$target]['production_eligible'])->toBeFalse()
        ->and(savedStep($first->stepId)->result_status)->toBe('unavailable');
    $this->assertDatabaseEmpty('intelligence_heads');
})->skip(fn () => extension_loaded('tensor'), 'Native tensor deterministic fitting is not qualified.');

it('continues a frozen distributed run under its original selection policy', function (string $version) {
    $service = app(DistributedTournament::class);
    $id = $service->start(distributedCohort());
    $row = DB::table('intelligence_tournament_runs')->where('run_id', $id)->first();
    $manifest = json_decode($row->manifest, true, flags: JSON_THROW_ON_ERROR);
    // Simulate the manifest produced by the previous deployed release.
    $manifest['distributed_policy']['version'] = $version;
    if ($version === TournamentBalanceComparison::DISTRIBUTED) {
        $manifest['thresholds']['action']['balance']['version'] = TournamentBalanceComparison::LEGACY_VERSION;
        unset($manifest['thresholds']['action']['balance']['profit']);
    } else {
        unset($manifest['thresholds']['action']['balance']);
        $manifest['selection_policy'] = RelativePrimaryQuality::SELECTION_POLICY;
    }
    if ($version === 'durable-steps-v1') {
        $manifest['selection_policy'] = 'folds_only_variant_and_algorithm_selection_single_selected_variant_holdout_no_fallback';
        foreach (TournamentComparison::TARGETS as $target => $_) {
            $manifest['thresholds'][$target] = ResearchAlgorithmParameters::validationThresholds($target);
        }
    }
    $bytes = ComparisonDigest::encode($manifest);
    DB::table('intelligence_tournament_runs')->where('run_id', $id)->update(['manifest' => $bytes, 'manifest_sha256' => hash('sha256', $bytes)]);
    $service->dispatch(1);
    $job = stepMessages()[0];
    $job->handle($service);
    expect(savedStep($job->stepId)->status)->toBe('completed')
        ->and(savedStep($job->stepId)->attempts)->toBe(1);
    expect(DB::table('intelligence_tournament_runs')->where('run_id', $id)->value('manifest'))->toBe($bytes);
})->with(['durable-steps-v1', 'durable-steps-relative-v2', TournamentBalanceComparison::DISTRIBUTED]);

it('keeps a worker with a different profit revision from committing a tournament result', function () {
    $service = app(DistributedTournament::class);
    $id = $service->start(distributedCohort());
    $row = DB::table('intelligence_tournament_runs')->where('run_id', $id)->first();
    $manifest = json_decode($row->manifest, true, flags: JSON_THROW_ON_ERROR);
    $manifest['thresholds']['action']['balance']['profit']['package']['reference'] = str_repeat('f', 40);
    $bytes = ComparisonDigest::encode($manifest);
    DB::table('intelligence_tournament_runs')->where('run_id', $id)->update([
        'manifest' => $bytes, 'manifest_sha256' => hash('sha256', $bytes),
    ]);
    $service->dispatch(1);
    $job = stepMessages()[0];

    $job->handle($service);

    expect(savedStep($job->stepId)->status)->toBe('pending');
    expect(savedStep($job->stepId)->last_error)->toContain('package revision');
    expect(savedStep($job->stepId)->result)->toBeNull();
    expect(DB::table('intelligence_tournament_runs')->where('run_id', $id)->value('manifest'))->toBe($bytes);
    $this->assertDatabaseEmpty('intelligence_heads');
});
