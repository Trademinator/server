<?php

use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\MarketIntelligence;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\ModelUnavailable;
use App\Domain\Intelligence\TrainingImplementation;
use Illuminate\Support\Facades\DB;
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

it('persists the learner identity for both targets and safely accepts legacy unmarked models', function () {
    $this->travelTo('2024-01-01 04:10:00 UTC');
    $manifest = IntelligenceFixtures::snapshot();
    $built = app(IntelligenceTrainer::class)->train($manifest['dataset_id']);
    $store = app(ModelStore::class);
    $artifact = $store->load($built['model_id']);
    $key = ModelStore::marketKey('kraken', 'BTC/USD', '1m');
    $compact = $store->latestReports([$key], readinessOnly: true)->get($key);

    foreach (['outcome', 'action'] as $target) {
        expect($artifact[$target]['algorithmic']['algorithm'])->toBe('weighted_knn');
        expect($compact[$target]['algorithmic']['algorithm'])->toBe('weighted_knn');
        unset($built[$target]['algorithmic']['algorithm']);
    }
    expect(ModelStore::isReadyReport($built))->toBeTrue();
    expect(ModelStore::intelligenceReadiness($built)['outcome']['ready'])->toBeTrue();
});

it('never serves or publishes an explicit unsupported production learner', function (string $target) {
    $this->travelTo('2024-01-01 04:10:00 UTC');
    $manifest = IntelligenceFixtures::snapshot();
    $built = app(IntelligenceTrainer::class)->train($manifest['dataset_id']);
    $store = app(ModelStore::class);
    $artifact = $store->load($built['model_id']);
    $artifact[$target]['algorithmic']['algorithm'] = 'random_forest';

    expect(fn () => $store->save($artifact))->toThrow(InvalidArgumentException::class, 'unsupported production algorithm');
    $this->assertDatabaseCount('intelligence_models', 1);

    $built[$target]['algorithmic']['algorithm'] = 'random_forest';
    DB::table('intelligence_models')->where('model_id', $built['model_id'])
        ->update(['report' => json_encode($built, JSON_THROW_ON_ERROR)]);
    $key = ModelStore::marketKey('kraken', 'BTC/USD', '1m');
    $compact = $store->latestReports([$key], readinessOnly: true)->get($key);
    $signal = app(MarketIntelligence::class)->predict('kraken', 'BTC/USD', '1m');

    expect(ModelStore::isReadyReport($compact))->toBeFalse();
    expect(ModelStore::intelligenceReadiness($compact)[$target])->toBe([
        'ready' => false, 'reason' => 'unsupported_model_algorithm',
    ]);
    expect(fn () => $store->forPrediction($built['model_id']))->toThrow(ModelUnavailable::class, 'unsupported_model_algorithm');
    expect($signal)->toMatchArray(['action' => 'hodl', 'reason' => 'unsupported_model_algorithm', 'confidence' => 0.0]);
    $this->assertDatabaseHas('intelligence_heads', ['market_key' => $key, 'model_id' => $built['model_id']]);
})->with(['outcome', 'action']);
