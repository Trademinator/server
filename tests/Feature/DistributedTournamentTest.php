<?php

use App\Domain\Intelligence\ComparisonDigest;
use App\Domain\Intelligence\DistributedTournament;
use App\Domain\Intelligence\FairResearchTournament;
use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\ModelStore;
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
    $this->artisan('trademinator:tournament-dispatch', ['cohort' => $hash])->assertSuccessful();
    Queue::assertPushed(EvaluateTournamentStep::class, 12);
    $this->assertDatabaseCount('tournament_distributed_runs', 1);
    $this->assertDatabaseEmpty('intelligence_tournaments');
});

it('starts only subscribed ready selected-period heads with present source artifacts when eligible dispatch is requested', function () {
    config([
        'intelligence.knn.min_train_size' => 36, 'intelligence.knn.test_size' => 12,
        'intelligence.knn.min_validation_rows' => 5, 'intelligence.knn.min_directional_predictions' => 1,
        'intelligence.patterns.enabled' => false, 'intelligence.horizon' => 2, 'intelligence.lookback' => 3,
        'intelligence.min_horizon_distance_observations' => 1, 'lead_lag.enabled' => false,
        'human_training.enabled' => false,
    ]);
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
    unset($manifest['thresholds']['action']['balance']);
    $manifest['selection_policy'] = RelativePrimaryQuality::SELECTION_POLICY;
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
})->with(['durable-steps-v1', 'durable-steps-relative-v2']);
