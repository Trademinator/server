<?php

use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\KnnSchemaFallback;
use App\Domain\Intelligence\KnowledgeWindow;
use App\Domain\Intelligence\MarketIntelligence;
use App\Domain\Intelligence\TrainingImplementation;
use App\Domain\Research\FeatureSchema;
use App\Jobs\TrainMarketIntelligence;
use Illuminate\Bus\UniqueLock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\IntelligenceFixtures;

beforeEach(function () {
    $path = sys_get_temp_dir().'/trademinator-generation-'.Str::uuid7();
    config([
        'research.path' => $path.'/research',
        'intelligence.path' => $path.'/models',
        'intelligence.knn.min_train_size' => 36,
        'intelligence.knn.test_size' => 12,
        'intelligence.knn.min_validation_rows' => 5,
        'intelligence.knn.min_directional_predictions' => 1,
        'intelligence.patterns.enabled' => false,
        'intelligence.horizon' => 2,
        'intelligence.lookback' => 3,
        'intelligence.min_horizon_distance_observations' => 1,
    ]);
});

afterEach(function () {
    File::deleteDirectory(dirname(config('research.path')));
});

it('releases a legacy queued job lock without releasing the new implementation job lock', function () {
    $this->travelTo('2024-01-01 04:10:00 UTC');
    $payload = new TrainMarketIntelligence('kraken', 'BTC/USD', '1m', '2024-01-01', 'core');
    unset($payload->trainingImplementationFingerprint);
    $legacy = unserialize(serialize($payload));
    $legacyKey = 'laravel_unique_job:'.hash('xxh128', $legacy->displayName()).':'
        .hash('sha256', 'kraken|BTC/USD|1m').':2024-01-01:core:'.IntelligenceTrainer::VERSION
        .':'.KnnSchemaFallback::VERSION.':'.KnowledgeWindow::TRAINING_POLICY;
    $oldLock = Cache::lock($legacyKey);
    expect($oldLock->get())->toBeTrue();
    $current = new TrainMarketIntelligence('kraken', 'BTC/USD', '1m', '2024-01-01', 'core');
    $locks = app(UniqueLock::class);
    expect($locks->acquire($current))->toBeTrue();

    $locks->release($legacy);

    expect($legacy->trainingImplementationFingerprint)->toBeNull();
    $probe = Cache::lock($legacyKey);
    expect($probe->get())->toBeTrue();
    expect($locks->acquire(new TrainMarketIntelligence('kraken', 'BTC/USD', '1m', '2024-01-01', 'core')))->toBeFalse();
    $probe->release();
    $locks->release($current);
});

it('deduplicates serialized retries while permitting another training implementation', function () {
    $job = new TrainMarketIntelligence('kraken', 'BTC/USD', '1m', '2024-01-01', 'core');
    $job->trainingImplementationFingerprint = 'previous-training-policy';
    $locks = app(UniqueLock::class);
    expect($locks->acquire($job))->toBeTrue();
    $retry = unserialize(serialize($job));
    $current = new TrainMarketIntelligence('kraken', 'BTC/USD', '1m', '2024-01-01', 'core');

    expect($locks->acquire($retry))->toBeFalse();
    expect($locks->acquire($current))->toBeTrue();

    expect($retry->trainingImplementationFingerprint)->toBe('previous-training-policy');
    $locks->release($retry);
    expect($locks->acquire($job))->toBeTrue();
    $locks->release($job);
    $locks->release($current);
});

it('rebuilds a legacy completed generation once under the current training implementation', function () {
    $this->travelTo('2024-01-01 04:10:00 UTC');
    $manifest = IntelligenceFixtures::snapshot();
    $generation = 'weekly-generation-before-exhaustive-search';
    $legacyGeneration = hash('sha256', $generation.'|'.FeatureSchema::VERSION.'|'.KnnSchemaFallback::VERSION
        .'|'.IntelligenceTrainer::VERSION.'|'.KnowledgeWindow::TRAINING_POLICY.'|rubix:'.\Rubix\ML\VERSION);
    $legacyId = (string) Str::uuid7();
    DB::table('intelligence_models')->insert([
        'model_id' => $legacyId,
        'dataset_id' => $manifest['dataset_id'],
        'market_key' => hash('sha256', 'kraken|BTC/USD|1m'),
        'status' => 'abstaining',
        'generation_key' => $legacyGeneration,
        'sha256' => str_repeat('0', 64),
        'report' => json_encode(['model_id' => $legacyId, 'status' => 'abstaining', 'reason' => 'no_eligible_k']),
        'created_at' => now(),
    ]);
    $service = app(MarketIntelligence::class);

    $built = $service->build('kraken', 'BTC/USD', '1m', $manifest['dataset_id'], generation: $generation);
    $retried = $service->build('kraken', 'BTC/USD', '1m', $manifest['dataset_id'], generation: $generation);

    expect($built['model_id'])->not->toBe($legacyId)->toBe($retried['model_id']);
    expect($built['training_implementation']['fingerprint'])->toBe(TrainingImplementation::fingerprint());
    $this->assertDatabaseCount('intelligence_models', 2);
    $this->assertDatabaseHas('intelligence_models', ['model_id' => $legacyId, 'generation_key' => $legacyGeneration]);
});
