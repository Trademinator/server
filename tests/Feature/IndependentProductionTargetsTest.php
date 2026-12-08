<?php

use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\KnnTuner;
use App\Domain\Intelligence\MarketIntelligence;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\ModelUnavailable;
use App\Domain\Intelligence\OutcomeKnnTuner;
use App\Domain\Intelligence\ProductionTargetAlgorithm;
use App\Domain\Intelligence\ProductionTargetPair;
use App\Domain\Intelligence\ProductionTargetSelector;
use App\Domain\Intelligence\TrainingImplementation;
use App\Domain\Intelligence\TrainingRuntime;
use App\Jobs\TrainMarketIntelligence;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\IntelligenceFixtures;

beforeEach(function () {
    $path = sys_get_temp_dir().'/trademinator-independent-targets-'.Str::uuid7();
    config([
        'research.path' => $path.'/research', 'intelligence.path' => $path.'/models',
        'intelligence.knn.min_train_size' => 36, 'intelligence.knn.test_size' => 12,
        'intelligence.knn.min_validation_rows' => 5, 'intelligence.knn.min_directional_predictions' => 1,
        'intelligence.patterns.enabled' => false, 'intelligence.horizon' => 2, 'intelligence.lookback' => 3,
        'intelligence.min_horizon_distance_observations' => 1,
        'lead_lag.enabled' => false,
    ]);
    $this->travelTo('2024-01-01 04:05:00 UTC');
});

afterEach(function () {
    File::deleteDirectory(dirname(config('research.path')));
});

it('trains both targets with independent parameter ranges and preserves their frozen provenance and inference', function () {
    config([
        'intelligence.targets.outcome.settings' => ['k_cap' => 8, 'min_confidence' => 0.62],
        'intelligence.targets.action.settings' => ['k_cap' => 13, 'min_confidence' => 0.66],
    ]);
    $manifest = IntelligenceFixtures::snapshot();
    $report = app(IntelligenceTrainer::class)->train($manifest['dataset_id']);
    $store = app(ModelStore::class);
    $artifact = $store->forPrediction($report['model_id']);

    expect($report['status'])->toBe('ready')
        ->and($report['settings']['k_cap'])->toBe(65)
        ->and($report['outcome']['algorithmic']['selection']['k_max'])->toBe(8)
        ->and($report['action']['algorithmic']['selection']['k_max'])->toBe(13)
        ->and($artifact['outcome']['algorithmic']['settings']['min_confidence'])->toBe(0.62)
        ->and($artifact['action']['algorithmic']['settings']['min_confidence'])->toBe(0.66);
    foreach (['outcome', 'action'] as $target) {
        $provenance = $artifact[$target]['algorithmic']['provenance'];
        expect($provenance)->toMatchArray([
            'target' => $target, 'algorithm' => 'weighted_knn', 'dataset_id' => $manifest['dataset_id'],
            'source_rows_sha256' => $manifest['rows_sha256'], 'trained_as_of_ms' => $manifest['as_of_ms'],
        ])->and($provenance['holdout_training_labels_available_by_ms'])->toBeLessThan($provenance['holdout_from_ms'])
            ->and($report[$target]['algorithmic']['provenance'])->toBe($provenance);
    }

    IntelligenceFixtures::feature(243, 0.21);
    IntelligenceFixtures::feature(244, 0.21);
    $service = app(MarketIntelligence::class);
    $before = $service->predict('kraken', 'BTC/USD', '1m');
    expect($before['reason'])->toBe('supported');
    config([
        'intelligence.targets.outcome.algorithm' => 'random_forest',
        'intelligence.targets.action.settings' => ['max_distance' => 0.0001, 'min_confidence' => 1.0],
        'intelligence.knn.max_distance' => 0.0001,
    ]);
    // Inference must dispatch from the immutable artifact, not the new training configuration.
    $after = $service->predict('kraken', 'BTC/USD', '1m');
    expect($after)->toBe($before);
    foreach (['outcome', 'action'] as $target) {
        expect($after['algorithm_diagnostics'][$target])->toMatchArray([
            'algorithm' => 'weighted_knn', 'target' => $target, 'model_id' => $report['model_id'],
            'policy' => $artifact[$target]['algorithmic']['provenance']['policy'],
        ]);
    }
    expect(fn () => app(IntelligenceTrainer::class)->train($manifest['dataset_id']))
        ->toThrow(InvalidArgumentException::class, 'Unsupported production algorithm for outcome');
    $this->assertDatabaseCount('intelligence_models', 1);
    $this->assertDatabaseHas('intelligence_heads', ['model_id' => $report['model_id']]);
});

it('does not use the Outcome tuning failure as the Action readiness result', function () {
    config(['intelligence.targets.outcome.settings' => ['k_cap' => 3]]);
    $manifest = IntelligenceFixtures::snapshot();
    $report = app(IntelligenceTrainer::class)->train($manifest['dataset_id']);
    expect($report['outcome']['algorithmic']['status'])->toBe('abstaining')
        ->and($report['action']['algorithmic']['status'])->toBe('ready')
        ->and(ModelStore::intelligenceReadiness($report)['outcome']['ready'])->toBeFalse()
        ->and(ModelStore::intelligenceReadiness($report)['action']['ready'])->toBeTrue()
        ->and($report['status'])->toBe('abstaining');
    $this->assertDatabaseEmpty('intelligence_heads');
});

it('preserves default generation identities while reserving separate target search budgets and identities for explicit overrides', function () {
    $default = hash('sha256', implode('|', [
        TrainingImplementation::VERSION, OutcomeKnnTuner::POLICY_VERSION,
        KnnTuner::POLICY_VERSION,
    ]));
    expect(TrainingImplementation::fingerprint())->toBe($default);
    $before = new TrainMarketIntelligence('kraken', 'BTC/USD', '1m', '2024-01-01');
    config([
        'intelligence.targets.outcome.settings' => ['k_cap' => 7, 'min_effective_neighbors' => 3.0],
        'intelligence.targets.action.settings' => ['k_cap' => 12, 'min_effective_neighbors' => 5.0],
    ]);
    $runs = TrainingRuntime::runCounts(config('intelligence'), config('lead_lag'), config('human_training'));
    expect($runs['outcome_candidates'])->toBe(4)
        ->and($runs['action_candidates'])->toBe(7)
        ->and(TrainingImplementation::fingerprint())->not->toBe($default);
    $after = new TrainMarketIntelligence('kraken', 'BTC/USD', '1m', '2024-01-01');
    expect($after->uniqueId())->not->toBe($before->uniqueId());
    expect(unserialize(serialize($before))->uniqueId())->toBe($before->uniqueId());
});

it('rejects unsupported or malformed target selections before training without changing an existing head', function (array $definition) {
    config(['intelligence.targets.action' => $definition]);

    expect(fn () => app(ProductionTargetSelector::class)->forTraining())->toThrow(InvalidArgumentException::class);
    expect(fn () => app(IntelligenceTrainer::class)->train('not-a-dataset'))->toThrow(InvalidArgumentException::class);
    $this->assertDatabaseEmpty('intelligence_models');
})->with([
    'research-only forest' => [['algorithm' => 'random_forest']],
    'invalid settings' => [['settings' => ['min_confidence' => 1.1]]],
    'invalid K' => [['settings' => ['k_cap' => 0]]],
    'shared validation override' => [['settings' => ['min_validation_rows' => 1]]],
]);

it('rejects mismatched target provenance in full and projected reports without moving a published head', function () {
    $manifest = IntelligenceFixtures::snapshot();
    $report = app(IntelligenceTrainer::class)->train($manifest['dataset_id']);
    $modelId = $report['model_id'];
    $key = ModelStore::marketKey('kraken', 'BTC/USD', '1m');
    $report['action']['algorithmic']['provenance']['target'] = 'outcome';
    DB::table('intelligence_models')->where('model_id', $modelId)->update(['report' => json_encode($report, JSON_THROW_ON_ERROR)]);

    $compact = app(ModelStore::class)->latestReports([$key], readinessOnly: true)->get($key);
    expect(ModelStore::supportsProductionAlgorithms($report))->toBeFalse()
        ->and(ModelStore::supportsProductionAlgorithms($compact))->toBeFalse();
    expect(fn () => app(ModelStore::class)->forPrediction($modelId))->toThrow(ModelUnavailable::class, 'unsupported_model_algorithm');
    $this->assertDatabaseHas('intelligence_heads', ['model_id' => $modelId]);
});

it('keeps mixed-learner report and signal metadata target-local while blocking unapproved production dispatch', function () {
    $knn = app(ProductionTargetSelector::class)->forTraining()->outcome;
    // Contract-only alternate learner; it is not a production registration.
    $tree = Mockery::mock(ProductionTargetAlgorithm::class);
    $tree->shouldReceive('target')->andReturn('action');
    $tree->shouldReceive('id')->andReturn('decision_tree');
    $tree->shouldReceive('policy')->andReturn('tree-fixture-policy');
    $tree->shouldReceive('settings')->andReturn(['max_height' => 8]);
    $tree->shouldReceive('ready')->with(['reason' => 'validated'])->andReturnTrue();
    $tree->shouldReceive('report')->with(['reason' => 'validated'])->andReturn(['reason' => 'validated']);
    $tree->shouldReceive('legacySignal')->andReturn([]);
    $tree->shouldReceive('predictionDiagnostics')->andReturn(['metrics' => ['margin' => 0.8]]);
    $pair = new ProductionTargetPair($knn, $tree);
    $manifest = IntelligenceFixtures::snapshot();
    $report = $pair->describeTraining('action', ['reason' => 'validated'], $manifest);

    expect($report['algorithm'])->toBe('decision_tree')
        ->and($report['settings'])->toBe(['max_height' => 8])
        ->and($report)->not->toHaveKey('k')
        ->and($report['provenance']['target'])->toBe('action');
    $signal = $pair->signalMetadata(['model_id' => 'fixture', 'action' => ['algorithmic' => $report]], [], []);
    expect($signal['algorithm_diagnostics']['outcome']['algorithm'])->toBe('weighted_knn')
        ->and($signal['algorithm_diagnostics']['action']['algorithm'])->toBe('decision_tree')
        ->and($signal)->not->toHaveKey('action_knn')
        ->and($signal)->not->toHaveKey('action_k');
    expect(fn () => $pair->assertApproved())->toThrow(InvalidArgumentException::class, 'Unsupported production algorithm for action');
});
