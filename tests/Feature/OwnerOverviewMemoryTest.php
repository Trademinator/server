<?php

use App\Domain\Features\FeatureEngine;
use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Research\FeatureSchema;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function ownerOverviewModelFixture(string $symbol, array $changes = [], bool $published = true): void
{
    $model = (string) Str::uuid7();
    $dataset = $changes['dataset_id'] ?? (string) Str::uuid7();
    $key = ModelStore::marketKey('kraken', $symbol, '15m');
    $report = array_replace_recursive([
        'model_id' => $model, 'dataset_id' => $dataset, 'source_rows_sha256' => str_repeat('a', 64),
        'exchange' => 'kraken', 'symbol' => $symbol, 'period' => '15m', 'status' => 'ready',
        'feature_version' => FeatureEngine::VERSION, 'validation_version' => IntelligenceTrainer::VERSION,
        'rubix_ml_major' => \Rubix\ML\VERSION, 'trained_as_of_ms' => now()->getTimestampMs(),
        'keys' => FeatureSchema::keys('core'), 'training_data' => ['schema' => 'core'],
        'outcome' => ['schema' => 'core', 'status' => 'ready', 'reason' => 'validated'],
        'action' => ['status' => 'ready', 'reason' => 'validated'],
    ], $changes);
    DB::table('research_datasets')->insert(['dataset_id' => $dataset, 'manifest' => '{}', 'created_at' => now()]);
    DB::table('intelligence_models')->insert([
        'model_id' => $model, 'dataset_id' => $dataset, 'market_key' => $key, 'status' => $report['status'],
        'sha256' => str_repeat('0', 64), 'report' => json_encode($report, JSON_THROW_ON_ERROR), 'created_at' => now(),
    ]);
    if ($published) {
        if ($report['outcome']['status'] === 'ready') {
            DB::table('intelligence_outcome_heads')->insert(['market_key' => $key, 'model_id' => $model,
                'outcome_id' => ModelStore::outcomeId($model), 'updated_at' => now()]);
        }
        DB::table('intelligence_heads')->insert(['market_key' => $key, 'model_id' => $model, 'updated_at' => now()]);
    }
}

it('preserves legacy and current readiness totals across batches while excluding unpublished reports', function () {
    $this->freezeTime();
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->getKey(), 'features.coingecko.enabled' => false,
        'intelligence.max_model_age_days' => 14]);
    foreach (range(0, 104) as $number) {
        $dataset = (string) Str::uuid7();
        $targets = [];
        foreach (['outcome', 'action'] as $target) {
            $targets[$target] = ['algorithm' => 'weighted_knn', 'status' => 'ready', 'provenance' => [
                'version' => 'production-target-v1', 'target' => $target, 'algorithm' => 'weighted_knn',
                'policy' => 'fixture', 'dataset_id' => $dataset, 'source_rows_sha256' => str_repeat('a', 64),
                'trained_as_of_ms' => now()->getTimestampMs(),
            ]];
        }
        $changes = match ($number % 5) {
            0 => [],
            1 => [
                'outcome' => ['algorithmic' => $targets['outcome']],
                'action' => ['status' => 'abstaining', 'reason' => 'holdout_failed',
                    'algorithmic' => [...$targets['action'], 'status' => 'abstaining']],
            ],
            2 => [
                'outcome' => ['status' => 'abstaining', 'reason' => 'holdout_failed',
                    'algorithmic' => [...$targets['outcome'], 'status' => 'abstaining']],
                'action' => ['algorithmic' => $targets['action']],
            ],
            3 => ['trained_as_of_ms' => now()->subDays(30)->getTimestampMs()],
            // Invalid informational Outcome provenance does not invalidate Action.
            4 => ['outcome' => ['algorithmic' => array_replace_recursive($targets['outcome'], [
                'provenance' => ['source_rows_sha256' => str_repeat('b', 64)],
            ])]],
        };
        ownerOverviewModelFixture('COIN'.$number.'/USD', ['dataset_id' => $dataset, ...$changes]);
    }
    ownerOverviewModelFixture('COIN1/USD', published: false);

    $this->actingAs($owner)->get(route('owner.overview'))->assertOk()
        ->assertViewHas('modelTotals', ['total' => 105, 'outcome' => 63, 'action' => 84, 'coingecko' => 0]);
});

it('renders the owner overview within a bounded memory budget for large reports across batches', function () {
    $this->freezeTime();
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->getKey(), 'features.coingecko.enabled' => false,
        'intelligence.max_model_age_days' => 14]);
    $diagnostics = array_fill(0, 2000, ['evaluation' => str_repeat('x', 250)]);
    foreach (range(1, 101) as $number) {
        ownerOverviewModelFixture('COIN'.$number.'/USD', [
            'outcome' => ['algorithmic' => ['selection' => ['candidates' => $diagnostics]]],
        ]);
    }
    unset($diagnostics);
    $originalLimit = ini_get('memory_limit');
    gc_collect_cycles();
    gc_mem_caches();
    $baseline = memory_get_usage(true);
    $budget = 32 * 1024 * 1024;
    // Use the production limit in isolation, allowing for fixtures retained by the complete suite.
    ini_set('memory_limit', (string) max(128 * 1024 * 1024, $baseline + $budget));
    memory_reset_peak_usage();

    try {
        $response = $this->actingAs($owner)->get(route('owner.overview'));
        $peakIncrease = memory_get_peak_usage(true) - $baseline;

        $response->assertOk()
            ->assertViewHas('modelTotals', ['total' => 101, 'outcome' => 101, 'action' => 101, 'coingecko' => 0]);
        expect($peakIncrease)->toBeLessThan($budget);
    } finally {
        ini_set('memory_limit', $originalLimit);
    }
});
