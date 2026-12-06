<?php

use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\TrainingImplementation;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\IntelligenceFixtures;

beforeEach(function () {
    $path = sys_get_temp_dir().'/trademinator-training-implementation-'.Str::uuid7();
    config(['research.path' => $path.'/research', 'intelligence.path' => $path.'/models',
        'intelligence.knn.min_train_size' => 36, 'intelligence.knn.test_size' => 12,
        'intelligence.knn.min_validation_rows' => 5, 'intelligence.knn.min_directional_predictions' => 1,
        'intelligence.patterns.enabled' => false, 'intelligence.horizon' => 2, 'intelligence.lookback' => 3,
        'intelligence.min_horizon_distance_observations' => 1]);
});

afterEach(function () {
    File::deleteDirectory(dirname(config('research.path')));
});

it('persists the loaded training policies while keeping compatible legacy reports ready', function () {
    $this->travelTo('2024-01-01 04:10:00 UTC');
    $manifest = IntelligenceFixtures::snapshot();

    $built = app(IntelligenceTrainer::class)->train($manifest['dataset_id']);
    $report = app(ModelStore::class)->report($built['model_id']);

    expect($report['training_implementation'])->toBe([
        'version' => 'knn-training-implementation-v1',
        'outcome_policy' => 'outcome-exhaustive-k-v1',
        'action_policy' => 'action-exhaustive-k-v1',
        'fingerprint' => TrainingImplementation::fingerprint(),
    ]);
    expect(ModelStore::isReadyReport($report))->toBeTrue();

    unset($report['training_implementation']);

    expect(ModelStore::isReadyReport($report))->toBeTrue();
});
