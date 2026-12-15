<?php

use App\Domain\Intelligence\HumanGuidance;
use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\MarketIntelligence;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\SignalDecisionMatrix;
use App\Domain\Research\DatasetStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\IntelligenceFixtures;

beforeEach(function () {
    $root = sys_get_temp_dir().'/trademinator-action-only-'.Str::uuid7();
    config([
        'research.path' => $root.'/research', 'intelligence.path' => $root.'/models',
        'intelligence.knn.min_train_size' => 36, 'intelligence.knn.test_size' => 12,
        'intelligence.knn.min_validation_rows' => 5, 'intelligence.knn.min_directional_predictions' => 1,
        'intelligence.patterns.enabled' => false, 'human_training.enabled' => false,
    ]);
});

afterEach(function () {
    File::deleteDirectory(dirname(config('research.path')));
});

it('publishes a SELL and its Action confidence alongside a supported super bullish Outcome', function () {
    $this->travelTo('2024-01-01 04:10:00 UTC');
    $manifest = IntelligenceFixtures::snapshot();
    $datasets = app(DatasetStore::class);
    [, $rows] = $datasets->load($manifest['dataset_id']);
    foreach ($rows as &$row) {
        $row['label'] = ['buy' => 'super_bear', 'hodl' => 'neutral', 'sell' => 'super_bull'][$row['action_label']];
    }
    unset($row);
    $bytes = implode('', array_map(fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR)."\n", $rows));
    $manifest['rows_sha256'] = hash('sha256', $bytes);
    $directory = $datasets->directory($manifest['dataset_id']);
    file_put_contents($directory.'/rows.jsonl', $bytes);
    file_put_contents($directory.'/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    DB::table('research_datasets')->where('dataset_id', $manifest['dataset_id'])
        ->update(['manifest' => json_encode($manifest, JSON_THROW_ON_ERROR)]);
    app(IntelligenceTrainer::class)->train($manifest['dataset_id']);
    IntelligenceFixtures::feature(250, 1.0);
    $this->travelTo('2024-01-01 04:11:00 UTC');

    $signal = app(MarketIntelligence::class)->predict('kraken', 'BTC/USD', '1m');

    expect($signal)->toMatchArray(['action' => 'sell', 'reason' => 'supported',
        'action_meaning' => 'supported_sell_by_action_intelligence']);
    expect($signal['scoring'])->toMatchArray(['version' => SignalDecisionMatrix::VERSION,
        'decision_mode' => 'action_only', 'resolved_action' => 'sell']);
    expect($signal['scoring']['outcome'])->toMatchArray(['outcome' => 'super_bull', 'reason' => 'supported']);
    expect($signal['confidence'])->toBe($signal['scoring']['action']['confidence']);
    expect($signal['neighbors'])->toBe($signal['scoring']['action']['neighbors']);
    expect($signal['effective_neighbors'])->toBe($signal['scoring']['action']['effective_neighbors']);
    expect($signal['similarity'])->toBe($signal['scoring']['action']['similarity']);
});

it('retains supported Action when optional Outcome and CoinGecko sidecars are missing', function () {
    $this->travelTo('2024-01-01 04:10:00 UTC');
    $manifest = IntelligenceFixtures::snapshot();
    $report = app(IntelligenceTrainer::class)->train($manifest['dataset_id']);
    $store = app(ModelStore::class);
    $model = $store->forPrediction($report['model_id']);
    config(['human_training.enabled' => true, 'human_training.trend_enabled' => true]);
    $model['outcome']['human'] = array_replace($model['outcome']['human'], [
        'version' => HumanGuidance::VERSION, 'status' => 'validated', 'influence' => true,
        'k' => 3, 'input_keys' => ['candle.body'], 'settings' => $model['settings'],
        'available_at_ms' => IntelligenceFixtures::START,
    ]);
    File::delete($store->humanKnowledgePath($model['model_id'], 'outcome'));
    $model['coingecko_insight']['status'] = 'validated';
    $model['coingecko_insight']['estimator_sha256'] = str_repeat('0', 64);
    $at = IntelligenceFixtures::START + 251 * 60000;

    $signal = app(MarketIntelligence::class)->inferPayload(
        $model, ['features' => ['candle.body' => 1.0]], [], $at, []
    );

    expect($signal)->toMatchArray(['action' => 'sell', 'reason' => 'supported', 'confidence' => 1.0]);
    expect($signal['scoring']['outcome']['reason'])->toBe('optional_outcome_unavailable');
    expect($signal['scoring']['coingecko_insight']['reason'])->toBe('optional_artifact_unavailable');
    expect($signal['scoring']['decision_mode'])->toBe('action_only');
});

it('retains supported Action when the optional Outcome learner is unsupported', function () {
    $this->travelTo('2024-01-01 04:10:00 UTC');
    $manifest = IntelligenceFixtures::snapshot();
    $report = app(IntelligenceTrainer::class)->train($manifest['dataset_id']);
    $model = app(ModelStore::class)->forPrediction($report['model_id']);
    $model['outcome']['algorithmic']['algorithm'] = 'retired_outcome_learner';
    $at = IntelligenceFixtures::START + 251 * 60000;

    $signal = app(MarketIntelligence::class)->inferPayload(
        $model, ['features' => ['candle.body' => 1.0]], [], $at, []
    );

    expect($signal)->toMatchArray(['action' => 'sell', 'reason' => 'supported', 'confidence' => 1.0]);
    expect($signal['scoring']['outcome']['reason'])->toBe('unsupported_outcome_algorithm');
    expect($signal['algorithm_diagnostics']['action']['target'])->toBe('action');
});

it('keeps Action abstention even when the optional Outcome is strongly bullish', function () {
    $this->travelTo('2024-01-01 04:10:00 UTC');
    $manifest = IntelligenceFixtures::snapshot();
    $report = app(IntelligenceTrainer::class)->train($manifest['dataset_id']);
    $model = app(ModelStore::class)->forPrediction($report['model_id']);
    $model['action']['algorithmic']['status'] = 'abstaining';
    $model['action']['algorithmic']['reason'] = 'holdout_failed';
    $at = IntelligenceFixtures::START + 251 * 60000;

    $signal = app(MarketIntelligence::class)->inferPayload(
        $model, ['features' => ['candle.body' => 0.0]], [], $at, []
    );

    expect($signal)->toMatchArray(['action' => 'hodl', 'reason' => 'knn_abstention', 'confidence' => 0.0]);
    expect($signal['scoring']['outcome'])->toMatchArray(['outcome' => 'bull', 'reason' => 'supported']);
    expect($signal['scoring']['decision_mode'])->toBe('abstaining');
});
