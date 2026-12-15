<?php

use App\Domain\Intelligence\AlgorithmicLabelBuilder;
use App\Domain\Intelligence\AlgorithmicLabelSets;
use App\Domain\Intelligence\KnowledgeWindow;
use App\Domain\Intelligence\PublishedTakerFee;
use App\Domain\Research\DatasetSnapshotBuilder;
use App\Domain\Research\DatasetStore;
use App\Domain\Research\SemanticLabels;
use App\Models\Ticker;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\IntelligenceFixtures;

beforeEach(function () {
    $this->travelTo('2024-01-01 04:10:00 UTC');
    config([
        'intelligence.knn.min_train_size' => 36,
        'intelligence.knn.test_size' => 12,
        'intelligence.knn.min_validation_rows' => 5,
        'intelligence.patterns.enabled' => false,
        'intelligence.horizon' => 2,
        'intelligence.lookback' => 3,
        'intelligence.min_horizon_distance_observations' => 1,
        'research.path' => sys_get_temp_dir().'/labels-'.Str::uuid7(),
    ]);
});

afterEach(function () {
    File::deleteDirectory(config('research.path'));
});

it('freezes labels independently of M2 features and reuses identical immutable results', function () {
    IntelligenceFixtures::candles();
    $until = now()->getTimestampMs();
    DB::table('market_features')->delete();

    $builder = app(AlgorithmicLabelBuilder::class);
    $first = $builder->build('kraken', 'BTC/USD', '1m', $until);
    expect(count($first['action_labels']))->toBeGreaterThan(0)
        ->and(count($first['outcome_labels']))->toBeGreaterThan(0)
        ->and($first['outcome_horizon'])->toBeGreaterThan(0)
        ->and(DB::table('market_features')->count())->toBe(0);

    $second = $builder->build('kraken', 'BTC/USD', '1m', $until);
    expect($second['label_set_id'])->toBe($first['label_set_id'])
        ->and($second['label_set_sha256'])->toBe($first['label_set_sha256']);
    $this->assertDatabaseCount('algorithmic_label_sets', 1);
});

it('keeps semantic label outcomes stable when a feature dataset uses a frozen set', function () {
    $this->travelTo('2024-01-02 00:00:00 UTC');
    IntelligenceFixtures::candles(700);
    $until = now()->getTimestampMs();
    $set = app(AlgorithmicLabelBuilder::class)->build('kraken', 'BTC/USD', '1m', $until);
    $snapshot = app(DatasetSnapshotBuilder::class)->build('kraken', 'BTC/USD', '1m',
        new SemanticLabels(2, 3), asOfMs: $until);

    [, $rows] = app(DatasetStore::class)->load($snapshot['dataset_id']);
    foreach ($rows as $row) {
        if (! isset($set['outcome_labels'][$row['microtimestamp']])) {
            continue;
        }
        expect($row['label'])->toBe($set['outcome_labels'][$row['microtimestamp']]['label']);
    }
    $this->assertDatabaseCount('algorithmic_label_sets', 1);
});

it('retains finalized Action rows while their informational Outcome horizon is unavailable', function () {
    IntelligenceFixtures::candles(110);
    $timestamp = IntelligenceFixtures::START + 90 * 60000;
    $asOf = IntelligenceFixtures::START + 110 * 60000;
    app(AlgorithmicLabelSets::class)->publish('kraken', 'BTC/USD', '1m', $asOf, [
        'as_of_ms' => $asOf,
        'action' => ['as_of_ms' => $asOf, 'horizon' => 500, 'action_counts' => ['buy' => 0, 'hold' => 0, 'sell' => 2]],
        'outcome_horizon' => 500,
        'action_labels' => [$timestamp => 'sell', $timestamp + 60000 => 'sell'],
        'action_available_at_ms' => [$timestamp => $timestamp + 120000, $timestamp + 60000 => $asOf + 60000],
        'outcome_labels' => [],
    ]);

    $manifest = app(DatasetSnapshotBuilder::class)->build('kraken', 'BTC/USD', '1m',
        new SemanticLabels(2, 3), schema: 'custom', custom: ['candle.body'], asOfMs: $asOf);
    [, $rows] = app(DatasetStore::class)->load($manifest['dataset_id']);

    expect($rows)->toHaveCount(1);
    expect($rows[0])->toMatchArray([
        'microtimestamp' => $timestamp, 'label' => null, 'action_label' => 'sell',
        'action_label_available_at_ms' => $timestamp + 120000,
        'label_available_at_ms' => $timestamp + 120000,
    ]);
    expect($manifest['label_definition']['horizon'])->toBe(500)
        ->and($manifest['skipped']['action_without_outcome'])->toBe(1);
});

it('rebuilds age-limited label caches and ignores later changes to the model lifetime', function () {
    IntelligenceFixtures::candles();
    $until = now()->getTimestampMs();
    $builder = app(AlgorithmicLabelBuilder::class);
    $first = $builder->build('kraken', 'BTC/USD', '1m', $until);
    $legacyProfile = hash('sha256', json_encode([
        'action_version' => AlgorithmicLabelSets::ACTION_VERSION,
        'outcome_version' => SemanticLabels::VERSION,
        'lookback' => (int) config('intelligence.lookback'),
        'minimum_pivot_distance_observations' => (int) config('intelligence.min_horizon_distance_observations'),
        'taker_fee' => app(PublishedTakerFee::class)->for('kraken', 'BTC/USD'),
    ], JSON_THROW_ON_ERROR));
    DB::table('algorithmic_label_sets')->where('label_set_id', $first['label_set_id'])
        ->update(['profile_sha256' => $legacyProfile]);

    $rebuilt = $builder->build('kraken', 'BTC/USD', '1m', $until);
    config(['intelligence.max_model_age_days' => 1]);
    $reused = $builder->build('kraken', 'BTC/USD', '1m', $until);

    expect($rebuilt['label_set_id'])->not->toBe($first['label_set_id'])
        ->and($reused['label_set_id'])->toBe($rebuilt['label_set_id']);
    $this->assertDatabaseCount('algorithmic_label_sets', 2);
});

it('rebuilds cached horizons that included an unclosed cutoff candle', function () {
    config(['intelligence.min_horizon_distance_observations' => 30,
        'exchange_fees.taker_overrides.kraken.rate' => 0.0]);
    $start = 1_700_000_000_000;
    $asOf = $start + 33 * 14_400_000;
    for ($index = 0; $index < 34; $index++) {
        $up = $index % 2 === 0;
        Ticker::query()->create(['exchange' => 'kraken', 'symbol' => 'BTC/USD', 'period' => '4h',
            'microtimestamp' => $start + $index * 14_400_000,
            'payload' => json_encode(['open' => $up ? '100' : '110', 'close' => $up ? '110' : '100',
                'high' => '111', 'low' => '99', 'volume' => '10'], JSON_THROW_ON_ERROR)]);
    }
    $sets = app(AlgorithmicLabelSets::class);
    $legacy = $sets->publish('kraken', 'BTC/USD', '4h', $asOf, [
        'as_of_ms' => $asOf,
        'action' => ['candles_examined' => 34, 'distance_observations' => 30, 'horizon' => 1],
        'outcome_horizon' => 1,
    ]);
    $legacyProfile = hash('sha256', json_encode([
        'action_version' => AlgorithmicLabelSets::ACTION_VERSION,
        'training_history_policy' => KnowledgeWindow::TRAINING_POLICY,
        'outcome_version' => SemanticLabels::VERSION,
        'lookback' => (int) config('intelligence.lookback'),
        'minimum_pivot_distance_observations' => 30,
        'taker_fee' => 0.0,
    ], JSON_THROW_ON_ERROR));
    DB::table('algorithmic_label_sets')->where('label_set_id', $legacy['label_set_id'])
        ->update(['profile_sha256' => $legacyProfile]);

    $rebuilt = app(AlgorithmicLabelBuilder::class)->build('kraken', 'BTC/USD', '4h', $asOf);

    expect($rebuilt['label_set_id'])->not->toBe($legacy['label_set_id']);
    expect($rebuilt['action'])->toMatchArray(['candles_examined' => 33, 'distance_observations' => 29]);
    expect($rebuilt['outcome_horizon'])->toBeNull();
    $this->assertDatabaseCount('algorithmic_label_sets', 2);
});
