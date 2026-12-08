<?php

use App\Domain\Intelligence\AlgorithmDiagnostics;
use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\MarketIntelligence;
use App\Domain\Intelligence\ModelStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\IntelligenceFixtures;

beforeEach(function () {
    $root = sys_get_temp_dir().'/trademinator-legacy-m456-'.Str::uuid7();
    config(['research.path' => $root.'/research', 'intelligence.path' => $root.'/models',
        'intelligence.knn.min_train_size' => 36, 'intelligence.knn.test_size' => 12,
        'intelligence.knn.min_validation_rows' => 5, 'intelligence.knn.min_directional_predictions' => 1,
        'intelligence.patterns.enabled' => false, 'intelligence.horizon' => 2, 'intelligence.lookback' => 3,
        'lead_lag.enabled' => false]);
    $this->travelTo('2024-01-01 04:05:00 UTC');
});

afterEach(function () {
    File::deleteDirectory(dirname(config('research.path')));
});

it('loads an unmarked legacy model without changing its prediction or rebuilding it', function (string $format) {
    $manifest = IntelligenceFixtures::snapshot();
    $report = app(IntelligenceTrainer::class)->train($manifest['dataset_id']);
    $store = app(ModelStore::class);
    $id = $report['model_id'];
    $model = $store->load($id);
    IntelligenceFixtures::feature(243, 0.21);
    IntelligenceFixtures::feature(244, 0.21);
    $service = app(MarketIntelligence::class);
    $before = $service->predict('kraken', 'BTC/USD', '1m');
    expect($before['reason'])->toBe('supported');

    // Reconstruct the persisted pre-M4.5 headers using the same frozen
    // training result. There is no new training or publication below.
    foreach (['outcome', 'action'] as $target) {
        foreach (['algorithm', 'settings', 'diagnostics', 'provenance'] as $field) {
            unset($model[$target]['algorithmic'][$field], $report[$target]['algorithmic'][$field]);
        }
        if ($format === 'm4-intelligence-v3') {
            unset($model[$target]['human']['knowledge']);
        } else {
            unset($model[$target]['human']['knowledge_sha256']);
            unlink($store->humanKnowledgePath($id, $target));
        }
        $model[$target === 'outcome' ? 'human_guidance' : 'candle_guidance'] = $model[$target]['human'];
    }
    if ($format === 'm4-intelligence-v1') {
        unset($model['knowledge_sha256']);
        unlink($store->knowledgePath($id));
    } else {
        unset($model['knowledge']);
    }
    $model['format_version'] = $report['format_version'] = $format;
    $bytes = serialize($model);
    file_put_contents($store->path($id), $bytes);
    $json = json_encode($report, JSON_THROW_ON_ERROR);
    DB::table('intelligence_models')->where('model_id', $id)->update(['report' => $json, 'sha256' => hash('sha256', $bytes)]);

    $store->verify($id);
    $compact = $store->latestReports([ModelStore::marketKey('kraken', 'BTC/USD', '1m')], readinessOnly: true)->first();
    expect(ModelStore::isReadyReport($compact))->toBeTrue();
    foreach (['outcome', 'action'] as $target) {
        $diagnostics = AlgorithmDiagnostics::production($report, $target);
        expect($diagnostics['algorithm'])->toBe('weighted_knn')
            ->and($diagnostics['source'])->toBe('legacy_report')
            ->and($diagnostics['parameters']['k']['value'])->toBe($report[$target]['algorithmic']['k']);
    }
    config(['intelligence.knn.max_distance' => 0.001, 'intelligence.targets.action.settings' => ['k_cap' => 3]]);
    $after = $service->predict('kraken', 'BTC/USD', '1m');
    expect($after['algorithm_diagnostics']['outcome']['policy'])->toBeNull();
    expect($after['algorithm_diagnostics']['action']['policy'])->toBeNull();
    unset($before['algorithm_diagnostics'], $after['algorithm_diagnostics']);
    expect($after)->toBe($before);
    expect(DB::table('intelligence_models')->where('model_id', $id)->value('report'))->toBe($json);
    expect(hash_file('sha256', $store->path($id)))->toBe(hash('sha256', $bytes));
    $this->assertDatabaseCount('intelligence_models', 1);
    $this->assertDatabaseHas('intelligence_heads', ['model_id' => $id]);
})->with(['m4-intelligence-v1', 'm4-intelligence-v2', 'm4-intelligence-v3']);
