<?php

use App\Domain\Intelligence\DistributedTournament;
use App\Domain\Intelligence\TournamentComparison;
use App\Domain\Operations\QueuePayload;
use App\Jobs\EvaluateTournamentStep;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\IntelligenceFixtures;

beforeEach(function () {
    $root = sys_get_temp_dir().'/trademinator-distributed-dbqueue-'.Str::uuid7();
    config(['research.path' => $root.'/research', 'intelligence.path' => $root.'/models',
        'queue.default' => 'database', 'intelligence.tournament.connection' => 'database']);
});

afterEach(function () {
    File::deleteDirectory(dirname(config('research.path')));
});

it('serializes actual database queue messages and safely consumes duplicate transport deliveries', function () {
    $source = IntelligenceFixtures::snapshot(240);
    $hash = app(TournamentComparison::class)->freeze($source['dataset_id'], 120);
    $service = app(DistributedTournament::class);
    $run = $service->start($hash);
    expect($service->dispatch(2)['queued'])->toBe(2);
    $this->assertDatabaseCount('jobs', 2);
    $queue = Queue::connection('database');
    $first = $queue->pop('tournament');
    $raw = $first->getRawBody();
    $details = app(QueuePayload::class)->read($raw);
    expect($details['class'])->toBe(EvaluateTournamentStep::class)
        ->and($details['options']['effortHint'])->toContain(':')
        ->and($details['_properties']['runId'])->toBe($run)
        ->and($details['_properties']['datasetId'])->toBe($source['dataset_id']);
    $first->fire();
    $queue->pushRaw($raw, 'tournament');
    $queue->pop('tournament')->fire();
    $queue->pop('tournament')->fire();
    $this->assertDatabaseEmpty('jobs');
    expect(DB::table('tournament_evaluation_steps')->where('status', 'completed')->count())->toBe(2)
        ->and((int) DB::table('tournament_evaluation_steps')->sum('attempts'))->toBe(2);
    $this->assertDatabaseHas('tournament_evaluation_steps', ['step_id' => $details['_properties']['stepId'], 'status' => 'completed', 'attempts' => 1]);
    $this->assertDatabaseEmpty('intelligence_heads');
});
