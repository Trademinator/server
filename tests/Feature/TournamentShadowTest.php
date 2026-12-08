<?php

use App\Domain\Intelligence\ModelEvaluation;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\TournamentShadow;
use App\Domain\Intelligence\ResearchTournament;
use App\Jobs\RunTournamentShadow;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\IntelligenceFixtures;

beforeEach(function () {
    $root = sys_get_temp_dir().'/trademinator-shadow-test-'.Str::uuid7();
    config(['research.path'=>$root.'/research', 'intelligence.path'=>$root.'/models']);
});

afterEach(function () {
    File::deleteDirectory(dirname(config('research.path')));
});

it('never publishes a challenger from missing, stale, or ineligible research', function () {
    $manifest=IntelligenceFixtures::snapshot(120);
    expect(fn () => app(TournamentShadow::class)->publish($manifest['dataset_id']))
        ->toThrow(RuntimeException::class);
    $tournament=app(ResearchTournament::class)->run($manifest['dataset_id'],110);
    DB::table('intelligence_tournaments')->where('dataset_id',$manifest['dataset_id'])
        ->update(['report'=>json_encode([...$tournament,'version'=>'obsolete'])]);
    expect(fn () => app(TournamentShadow::class)->publish($manifest['dataset_id']))
        ->toThrow(RuntimeException::class);
    $this->assertDatabaseCount('tournament_shadow_models',0);
    $this->assertDatabaseCount('intelligence_heads',0);
});

it('dispatches prediction and scoring only to the research queue', function () {
    Queue::fake();
    config(['queue.default'=>'database']);
    $this->artisan('trademinator:shadow',['mode'=>'predict'])->assertSuccessful();
    $this->artisan('trademinator:shadow',['mode'=>'score'])->assertSuccessful();
    Queue::assertNotPushed(RunTournamentShadow::class);
    $this->assertDatabaseCount('market_signals',0);
});

it('does not allow an invalid shadow action', function () {
    $this->artisan('trademinator:shadow',['mode'=>'trade'])->assertFailed();
});

it('records the fitted shadow learner parameters separately from tournament qualification', function () {
    $manifest = IntelligenceFixtures::snapshot(120);
    $datasetId = $manifest['dataset_id'];
    DB::table('intelligence_tournaments')->insert([
        'dataset_id' => $datasetId,
        'market_key' => ModelStore::marketKey('kraken', 'BTC/USD', '1m'),
        'report' => json_encode([
            'version' => ResearchTournament::VERSION,
            'tasks' => [
                'outcome' => ['research_leader' => 'random_forest', 'candidates' => ['random_forest' => ['eligible' => true]]],
                'action' => ['research_leader' => 'weighted_knn', 'candidates' => ['weighted_knn' => ['eligible' => true]]],
            ],
        ], JSON_THROW_ON_ERROR),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $created = app(TournamentShadow::class)->publish($datasetId);
    $summary = array_column(app(ModelEvaluation::class)->shadowSummary($datasetId), 'diagnostics', 'task');

    expect($created)->toHaveCount(2)
        ->and($summary['outcome']['family'])->toBe('shadow')
        ->and($summary['outcome']['parameters']['trees']['value'])->toBe(12)
        ->and($summary['outcome']['parameters'])->not->toHaveKey('k')
        ->and($summary['action']['parameters']['k']['value'])->toBe(9)
        ->and($summary['action']['parameters'])->not->toHaveKey('max_distance')
        ->and($summary['outcome']['validation']['status'])->toBe('not_evaluated_on_published_artifact');
    $this->assertDatabaseCount('intelligence_heads', 0);
});
