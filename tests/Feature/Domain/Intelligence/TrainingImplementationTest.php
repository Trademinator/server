<?php

use App\Domain\Intelligence\AlgorithmDiagnostics;
use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\MarketIntelligence;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\ModelUnavailable;
use App\Domain\Intelligence\SignalDecisionMatrix;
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
        'version' => TrainingImplementation::VERSION,
        'outcome_policy' => 'outcome-exhaustive-k-v1',
        'action_policy' => 'action-exhaustive-k-v1',
        'decision_policy' => SignalDecisionMatrix::VERSION,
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

it('rejects publication of an explicit unsupported production learner', function (string $target) {
    $this->travelTo('2024-01-01 04:10:00 UTC');
    $manifest = IntelligenceFixtures::snapshot();
    $built = app(IntelligenceTrainer::class)->train($manifest['dataset_id']);
    $store = app(ModelStore::class);
    $artifact = $store->load($built['model_id']);
    $artifact[$target]['algorithmic']['algorithm'] = 'random_forest';

    expect(fn () => $store->save($artifact))->toThrow(InvalidArgumentException::class, 'unsupported production algorithm');
    $this->assertDatabaseCount('intelligence_models', 1);
})->with(['outcome', 'action']);

it('does not serve an unsupported Action learner', function () {
    $this->travelTo('2024-01-01 04:10:00 UTC');
    $manifest = IntelligenceFixtures::snapshot();
    $built = app(IntelligenceTrainer::class)->train($manifest['dataset_id']);
    $store = app(ModelStore::class);

    $built['action']['algorithmic']['algorithm'] = 'random_forest';
    DB::table('intelligence_models')->where('model_id', $built['model_id'])
        ->update(['report' => json_encode($built, JSON_THROW_ON_ERROR)]);
    $key = ModelStore::marketKey('kraken', 'BTC/USD', '1m');
    $compact = $store->latestReports([$key], readinessOnly: true)->get($key);
    $signal = app(MarketIntelligence::class)->predict('kraken', 'BTC/USD', '1m');

    expect(ModelStore::isReadyReport($compact))->toBeFalse();
    expect(ModelStore::intelligenceReadiness($compact)['action'])->toBe([
        'ready' => false, 'reason' => 'unsupported_model_algorithm',
    ]);
    expect(fn () => $store->forPrediction($built['model_id']))->toThrow(ModelUnavailable::class, 'unsupported_model_algorithm');
    expect($signal)->toMatchArray(['action' => 'hodl', 'reason' => 'unsupported_model_algorithm', 'confidence' => 0.0]);
    $this->assertDatabaseHas('intelligence_heads', ['market_key' => $key, 'model_id' => $built['model_id']]);
});

it('preserves the Action decision when an existing informational Outcome learner is unsupported', function () {
    $this->travelTo('2024-01-01 04:05:00 UTC');
    config(['lead_lag.enabled' => false]);
    $manifest = IntelligenceFixtures::snapshot();
    $report = app(IntelligenceTrainer::class)->train($manifest['dataset_id']);
    $store = app(ModelStore::class);
    $model = $store->forPrediction($report['model_id']);
    IntelligenceFixtures::feature(243, 0.21);
    IntelligenceFixtures::feature(244, 0.21);
    $service = app(MarketIntelligence::class);
    $before = $service->predict('kraken', 'BTC/USD', '1m');
    expect($before['reason'])->toBe('supported');

    $model['outcome']['algorithmic']['algorithm'] = $report['outcome']['algorithmic']['algorithm'] = 'random_forest';
    $bytes = serialize($model);
    file_put_contents($store->path($report['model_id']), $bytes);
    DB::table('intelligence_models')->where('model_id', $report['model_id'])->update([
        'report' => json_encode($report, JSON_THROW_ON_ERROR), 'sha256' => hash('sha256', $bytes),
    ]);
    $key = ModelStore::marketKey('kraken', 'BTC/USD', '1m');
    $compact = $store->latestReports([$key], readinessOnly: true)->get($key);
    $after = $service->predict('kraken', 'BTC/USD', '1m');

    expect(ModelStore::isReadyReport($compact))->toBeTrue();
    expect(ModelStore::intelligenceReadiness($compact)['outcome'])->toBe([
        'ready' => false, 'reason' => 'unsupported_model_algorithm',
    ]);
    expect(ModelStore::intelligenceReadiness($compact)['action']['ready'])->toBeTrue();
    expect($after)->toMatchArray([
        'action' => $before['action'], 'confidence' => $before['confidence'], 'reason' => $before['reason'],
    ]);
    expect($after['scoring']['outcome_core']['reason'])->toBe('unsupported_outcome_algorithm');
    $this->assertDatabaseCount('intelligence_models', 1);
    $this->assertDatabaseHas('intelligence_heads', ['market_key' => $key, 'model_id' => $report['model_id']]);
});

it('stores independent parameter selections and holdout diagnostics with the frozen model settings', function () {
    $this->travelTo('2024-01-01 04:10:00 UTC');
    config(['intelligence.knn.max_distance' => 0.2, 'intelligence.knn.k_cap' => 15]);
    $manifest = IntelligenceFixtures::snapshot();
    $built = app(IntelligenceTrainer::class)->train($manifest['dataset_id']);
    config(['intelligence.knn.max_distance' => 0.1, 'intelligence.knn.k_cap' => 10]);
    $report = app(ModelStore::class)->report($built['model_id']);

    foreach (['outcome', 'action'] as $target) {
        $automatic = $report[$target]['algorithmic'];
        $diagnostics = AlgorithmDiagnostics::production($report, $target);
        expect($diagnostics['target'])->toBe($target)
            ->and($diagnostics['source'])->toBe('recorded')
            ->and($diagnostics['parameters']['max_distance']['value'])->toBe(0.2)
            ->and($diagnostics['parameters']['k_cap']['value'])->toBe(15)
            ->and($diagnostics['parameters']['k']['value'])->toBe($automatic['k'])
            ->and($diagnostics['optimization']['ranges']['k'])->toBe(['min' => 4, 'max' => 15, 'step' => 1])
            ->and($diagnostics['statistics']['training_rows']['value'])->toBe($report['training_data'][$target.'_tuning_rows'])
            ->and($diagnostics['statistics']['holdout_rows']['value'])->toBe($report['training_data'][$target.'_holdout_rows'])
            ->and($diagnostics['statistics']['training_ms']['value'])->toBeGreaterThanOrEqual(0)
            ->and($diagnostics['validation']['holdout_eligible'])->toBe($automatic['holdout']['eligible'])
            ->and($diagnostics['validation']['gates'])->toBe($automatic['holdout']['gates']);
    }
    expect($report['outcome']['algorithmic']['diagnostics']['validation']['primary_metric'])->toBe('supported_macro_f1');
    expect($report['action']['algorithmic']['diagnostics']['validation']['primary_metric'])->toBe('semantic_precision');
});
