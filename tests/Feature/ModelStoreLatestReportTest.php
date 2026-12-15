<?php

use App\Domain\Features\FeatureEngine;
use App\Domain\Intelligence\AlgorithmDiagnostics;
use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\ModelStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function latestReportFixture(string $key, string $id, string $createdAt, array $report): void
{
    $dataset = (string) Str::uuid7();
    DB::table('research_datasets')->insert([
        'dataset_id' => $dataset, 'manifest' => '{}', 'created_at' => $createdAt,
    ]);
    DB::table('intelligence_models')->insert([
        'model_id' => $id, 'dataset_id' => $dataset, 'market_key' => $key,
        'status' => $report['status'], 'sha256' => str_repeat('0', 64),
        'report' => json_encode($report, JSON_THROW_ON_ERROR), 'created_at' => $createdAt,
    ]);
}

it('reads the latest failed attempt without replacing the published report or loading artifacts', function () {
    $key = ModelStore::marketKey('bitso', 'BTC/MXN', '4h');
    $published = (string) Str::uuid7();
    $candidate = (string) Str::uuid7();
    latestReportFixture($key, $published, '2026-10-21 20:00:00', [
        'model_id' => $published, 'status' => 'ready',
    ]);
    latestReportFixture($key, $candidate, '2026-11-26 00:12:40', [
        'status' => 'abstaining', 'reason' => 'outcome_knn_unavailable',
        'outcome' => ['status' => 'abstaining', 'reason' => 'no_eligible_k'],
        'action' => ['status' => 'ready', 'reason' => 'validated'],
    ]);
    DB::table('intelligence_heads')->insert([
        'market_key' => $key, 'model_id' => $published, 'updated_at' => '2026-10-21 20:00:00',
    ]);
    config(['intelligence.path' => '/missing-artifacts-must-not-be-read']);

    $store = app(ModelStore::class);
    $latest = $store->latestReport('bitso', 'BTC/MXN', '4h');

    expect($latest)->toMatchArray([
        'model_id' => $candidate, 'created_at' => '2026-11-26 00:12:40',
        'status' => 'abstaining', 'reason' => 'outcome_knn_unavailable',
        'action' => ['status' => 'ready', 'reason' => 'validated'],
    ]);
    expect($store->currentReport('bitso', 'BTC/MXN', '4h')['model_id'])->toBe($published);
    $this->assertDatabaseHas('intelligence_heads', ['market_key' => $key, 'model_id' => $published]);
});

it('projects readiness in SQL without hydrating large report diagnostics', function () {
    $key = ModelStore::marketKey('bitso', 'BTC/MXN', '4h');
    $id = (string) Str::uuid7();
    $report = [
        'model_id' => $id, 'status' => 'abstaining', 'reason' => 'no_eligible_k',
        'feature_version' => 'example', 'validation_version' => 'example',
        'rubix_ml_major' => 'example', 'trained_as_of_ms' => 1234567890000,
        'keys' => ['candle.direction'],
        'outcome' => [
            'schema' => 'custom', 'status' => 'abstaining', 'reason' => 'no_eligible_k',
            'algorithmic' => ['status' => 'abstaining'], 'human' => ['status' => 'validated'],
        ],
        'action' => [
            'status' => 'ready', 'reason' => 'validated',
            'algorithmic' => ['status' => 'ready'], 'human' => ['status' => 'abstaining'],
        ],
        'diagnostic_payload' => str_repeat('x', 1500000),
    ];
    latestReportFixture($key, $id, '2026-11-26 00:12:40', $report);

    $compact = app(ModelStore::class)->latestReports([$key], readinessOnly: true)->get($key);

    expect($compact['model_id'])->toBe($id)
        ->and($compact['status'])->toBe('abstaining')
        ->and($compact['outcome']['reason'])->toBe('no_eligible_k')
        ->and($compact['outcome']['human']['status'])->toBe('validated')
        ->and($compact['action']['status'])->toBe('ready')
        ->and($compact['keys'])->toBe(['candle.direction'])
        ->and($compact['trained_as_of_ms'])->toBe(1234567890000)
        ->and(array_key_exists('diagnostic_payload', $compact))->toBeFalse()
        ->and(strlen(json_encode($compact, JSON_THROW_ON_ERROR)))->toBeLessThan(4000);

    expect(app(ModelStore::class)->latestReports([$key])->get($key)['diagnostic_payload'])
        ->toHaveLength(1500000);

    $published = DB::table('intelligence_models as models')
        ->selectRaw(ModelStore::readinessReportSql('models.report').' as report')
        ->where('models.model_id', $id)->value('report');
    expect(json_decode($published, true, flags: JSON_THROW_ON_ERROR)['action']['status'])->toBe('ready');
});

it('uses the shared or Action schema with a strict fallback for legacy Outcome metadata', function (?string $schema, ?string $trainingSchema, ?string $actionSchema, bool $ready, string $reason) {
    $this->freezeTime();
    $key = ModelStore::marketKey('bitso', 'BTC/MXN', '4h');
    $id = (string) Str::uuid7();
    $report = [
        'status' => 'ready', 'validation_version' => IntelligenceTrainer::VERSION,
        'feature_version' => FeatureEngine::VERSION,
        'rubix_ml_major' => \Rubix\ML\VERSION, 'trained_as_of_ms' => now()->getTimestampMs(),
        'keys' => ['candle.direction'], 'training_data' => ['schema' => $trainingSchema],
        'outcome' => ['schema' => $schema, 'status' => 'ready', 'reason' => 'validated'],
        'action' => ['schema' => $actionSchema, 'status' => 'ready', 'reason' => 'validated'],
    ];
    latestReportFixture($key, $id, '2026-11-26 00:12:40', $report);

    $compact = app(ModelStore::class)->latestReports([$key], readinessOnly: true)->get($key);
    $listing = ModelStore::decodeListingReport(DB::table('intelligence_models')->where('model_id', $id)
        ->selectRaw(ModelStore::listingReportSql('report').' as report')->value('report'));

    expect($compact['outcome']['schema'])->toBe($schema);
    expect($compact['action']['schema'])->toBe($actionSchema);
    expect($listing['action']['schema'] ?? null)->toBe($actionSchema);
    $expected = ['outcome' => ['ready' => $ready, 'reason' => $reason],
        'action' => ['ready' => $ready, 'reason' => $reason]];
    expect(ModelStore::intelligenceReadiness($report))->toBe($expected);
    expect(ModelStore::intelligenceReadiness($compact))->toBe($expected);
    expect(ModelStore::intelligenceReadiness($listing))->toBe($expected);
    expect(ModelStore::isReadyReport($report))->toBe($ready);
    expect(ModelStore::isReadyReport($compact))->toBe($ready);
    expect(ModelStore::isReadyReport($listing))->toBe($ready);
})->with([
    'missing Outcome schema uses shared schema' => [null, 'custom', null, true, 'validated'],
    'Action schema works without shared or Outcome schema' => [null, null, 'custom', true, 'validated'],
    'Action schema takes precedence over invalid Outcome schema' => ['null', null, 'custom', true, 'validated'],
    'legacy Outcome schema remains supported' => ['custom', null, null, true, 'validated'],
    'invalid informational schema cannot block Action' => ['null', 'custom', null, true, 'validated'],
    'literal null is an unsupported shared schema' => ['custom', 'null', 'custom', false, 'model_schema_outdated'],
    'invalid Action schema cannot fall through to Outcome' => ['custom', null, 'null', false, 'model_schema_outdated'],
    'missing shared and target schemas' => [null, null, null, false, 'model_schema_outdated'],
]);

it('preserves strict provenance comparisons when projecting nullable and typed metadata', function (string|int|null $sourceHash, string|int|null $provenanceHash, bool $ready, string $reason) {
    $this->freezeTime();
    $key = ModelStore::marketKey('bitso', 'BTC/MXN', '4h');
    $id = (string) Str::uuid7();
    $trainedAt = now()->getTimestampMs();
    $provenance = [
        'version' => 'production-target-v1', 'target' => 'outcome', 'algorithm' => 'weighted_knn',
        'policy' => 'readiness-test-v1', 'dataset_id' => null,
        'source_rows_sha256' => $provenanceHash, 'trained_as_of_ms' => $trainedAt,
    ];
    $report = [
        'status' => 'ready', 'dataset_id' => null, 'source_rows_sha256' => $sourceHash,
        'feature_version' => FeatureEngine::VERSION,
        'validation_version' => IntelligenceTrainer::VERSION,
        'rubix_ml_major' => \Rubix\ML\VERSION, 'trained_as_of_ms' => $trainedAt,
        'keys' => ['candle.direction'], 'training_data' => ['schema' => 'custom'],
        'outcome' => ['status' => 'ready', 'reason' => 'validated',
            'algorithmic' => ['algorithm' => 'weighted_knn', 'provenance' => $provenance]],
        'action' => ['status' => 'ready', 'reason' => 'validated'],
    ];
    latestReportFixture($key, $id, '2026-11-26 00:12:40', $report);

    $compact = app(ModelStore::class)->latestReports([$key], readinessOnly: true)->get($key);

    expect($compact['dataset_id'])->toBeNull();
    expect($compact['source_rows_sha256'])->toBe($sourceHash);
    expect($compact['trained_as_of_ms'])->toBe($trainedAt);
    expect($compact['outcome']['algorithmic']['provenance'])->toBe($provenance);
    $expected = ['outcome' => ['ready' => $ready, 'reason' => $reason],
        'action' => ['ready' => true, 'reason' => 'validated']];
    expect(ModelStore::intelligenceReadiness($report))->toBe($expected);
    expect(ModelStore::intelligenceReadiness($compact))->toBe($expected);
})->with([
    'matching null metadata' => [null, null, true, 'validated'],
    'matching literal null strings' => ['null', 'null', true, 'validated'],
    'matching integer metadata' => [42, 42, true, 'validated'],
    'different metadata types' => ['42', 42, false, 'unsupported_model_algorithm'],
    'null differs from the literal null string' => [null, 'null', false, 'unsupported_model_algorithm'],
]);

it('requires the current shared feature version for full and projected readiness', function (?string $version, bool $ready) {
    $this->freezeTime();
    $key = ModelStore::marketKey('bitso', 'BTC/MXN', '4h');
    $id = (string) Str::uuid7();
    $report = [
        'status' => 'ready', 'feature_version' => $version,
        'validation_version' => IntelligenceTrainer::VERSION,
        'rubix_ml_major' => \Rubix\ML\VERSION, 'trained_as_of_ms' => now()->getTimestampMs(),
        'keys' => ['candle.direction'], 'training_data' => ['schema' => 'custom'],
        'outcome' => ['status' => 'ready', 'reason' => 'validated'],
        'action' => ['status' => 'ready', 'reason' => 'validated'],
    ];
    latestReportFixture($key, $id, '2026-11-26 00:12:40', $report);
    $compact = app(ModelStore::class)->latestReports([$key], readinessOnly: true)->get($key);
    $state = ['ready' => $ready, 'reason' => $ready ? 'validated' : 'model_version_mismatch'];

    expect(ModelStore::isReadyReport($report))->toBe($ready);
    expect(ModelStore::isReadyReport($compact))->toBe($ready);
    expect(ModelStore::intelligenceReadiness($report))->toBe(['outcome' => $state, 'action' => $state]);
    expect(ModelStore::intelligenceReadiness($compact))->toBe(['outcome' => $state, 'action' => $state]);
})->with([
    'current feature version' => [FeatureEngine::VERSION, true],
    'obsolete feature version' => ['obsolete-features', false],
    'missing feature version' => [null, false],
]);

it('selects one deterministic latest attempt per requested market and period in one query', function () {
    $fourHourKey = ModelStore::marketKey('bitso', 'BTC/MXN', '4h');
    $hourKey = ModelStore::marketKey('bitso', 'BTC/MXN', '1h');
    $otherKey = ModelStore::marketKey('kraken', 'BTC/MXN', '4h');
    $older = '01900000-0000-7000-8000-000000000099';
    $tieFirst = '01900000-0000-7000-8000-000000000001';
    $tieLast = '01900000-0000-7000-8000-000000000002';
    $hourModel = '01900000-0000-7000-8000-000000000003';
    latestReportFixture($fourHourKey, $older, '2026-11-24 00:00:00', ['status' => 'ready']);
    latestReportFixture($fourHourKey, $tieFirst, '2026-11-25 00:00:00', ['status' => 'ready']);
    latestReportFixture($fourHourKey, $tieLast, '2026-11-25 00:00:00', ['status' => 'abstaining']);
    latestReportFixture($hourKey, $hourModel, '2026-11-25 01:00:00', ['status' => 'ready']);
    latestReportFixture($otherKey, (string) Str::uuid7(), '2026-11-26 00:00:00', ['status' => 'ready']);
    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $reports = app(ModelStore::class)->latestReports([$fourHourKey, $hourKey, $fourHourKey]);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    expect($reports->map(fn (array $report): string => $report['model_id'])->all())->toEqual([
        $fourHourKey => $tieLast, $hourKey => $hourModel,
    ]);
    expect($queries)->toHaveCount(1);
});

it('returns no latest report for an unbuilt market and skips queries for an empty market set', function () {
    $store = app(ModelStore::class);

    expect($store->latestReport('bitso', 'BTC/MXN', '4h'))->toBeNull();
    DB::enableQueryLog();
    DB::flushQueryLog();
    try {
        $reports = $store->latestReports([]);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    expect($reports)->toBeEmpty();
    expect($queries)->toBeEmpty();
});

it('returns the latest reports across batches while deduplicating keys and omitting unbuilt markets', function () {
    $expected = [];
    foreach (range(1, 101) as $number) {
        $key = ModelStore::marketKey('bitso', 'COIN'.$number.'/MXN', '4h');
        $latest = (string) Str::uuid7();
        latestReportFixture($key, (string) Str::uuid7(), '2026-11-24 00:00:00', ['status' => 'ready']);
        latestReportFixture($key, $latest, '2026-11-25 00:00:00', ['status' => 'abstaining']);
        $expected[$key] = $latest;
    }
    $keys = array_keys($expected);
    $missing = ModelStore::marketKey('bitso', 'UNBUILT/MXN', '4h');
    $requested = [...$keys, $missing, $keys[0], $keys[100], $missing];
    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $reports = app(ModelStore::class)->latestReports($requested);
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    expect($reports->map(fn (array $report): string => $report['model_id'])->all())->toEqual($expected);
    expect($queries)->toHaveCount(2);
    expect(array_count_values(array_merge(...array_column($queries, 'bindings'))))
        ->toEqual(array_fill_keys([...$keys, $missing], 1));
});

it('sees newer builds and newly built markets when reusing the same store', function () {
    $key = ModelStore::marketKey('bitso', 'BTC/MXN', '4h');
    $unbuilt = ModelStore::marketKey('bitso', 'ETH/MXN', '4h');
    $first = (string) Str::uuid7();
    latestReportFixture($key, $first, '2026-11-24 00:00:00', ['status' => 'ready']);
    $store = app(ModelStore::class);
    expect($store->latestReports([$key, $unbuilt])->map(fn (array $report): string => $report['model_id'])->all())
        ->toEqual([$key => $first]);
    $newer = (string) Str::uuid7();
    $newlyBuilt = (string) Str::uuid7();
    latestReportFixture($key, $newer, '2026-11-25 00:00:00', ['status' => 'abstaining']);
    latestReportFixture($unbuilt, $newlyBuilt, '2026-11-25 00:00:00', ['status' => 'ready']);

    $reports = $store->latestReports([$key, $unbuilt]);

    expect($reports->map(fn (array $report): string => $report['model_id'])->all())
        ->toEqual([$key => $newer, $unbuilt => $newlyBuilt]);
});

it('projects list diagnostics without candidate arrays or traces while preserving metadata and explicit null K', function () {
    $key = ModelStore::marketKey('bitso', 'BTC/MXN', '4h');
    $id = (string) Str::uuid7();
    $large = str_repeat('x', 500000);
    $report = [
        'status' => 'ready', 'exchange' => 'bitso', 'symbol' => 'BTC/MXN', 'period' => '4h',
        'k' => 15,
        'outcome' => ['algorithmic' => ['algorithm' => 'weighted_knn', 'k' => null,
            'selection' => ['k_min' => 4, 'k_max' => 50, 'candidates' => [$large], 'folds' => [$large]],
            'holdout' => ['macro_f1' => 0.75, 'trace' => [$large]]]],
        'action' => ['algorithmic' => ['algorithm' => 'random_forest',
            'diagnostics' => AlgorithmDiagnostics::snapshot('random_forest', 'action', 'production', 'recorded',
                ['trees' => ['type' => 'integer', 'value' => 12, 'label' => 'Trees', 'mode' => 'fixed']],
                ['strategy' => 'fixed_parameters'], ['status' => 'evaluated', 'metrics' => ['precision' => ['value' => null]]])]],
        'diagnostic_payload' => $large,
    ];
    latestReportFixture($key, $id, '2026-11-26 00:12:40', $report);

    $raw = DB::table('intelligence_models')->where('model_id', $id)
        ->selectRaw(ModelStore::listingReportSql('report').' as report')->value('report');
    $summary = ModelStore::decodeListingReport($raw);

    expect(strlen($raw))->toBeLessThan(10000)
        ->and($summary['outcome']['algorithmic']['selection'])->toBe(['k_min' => 4, 'k_max' => 50])
        ->and($summary['outcome']['algorithmic']['holdout'])->toBe(['macro_f1' => 0.75])
        ->and($summary['outcome']['algorithmic'])->toHaveKey('k')
        ->and($summary['outcome']['algorithmic']['k'])->toBeNull()
        ->and($summary)->not->toHaveKey('action_k')
        ->and($summary['action']['algorithmic']['diagnostics'])->toBe($report['action']['algorithmic']['diagnostics'])
        ->and($summary)->not->toHaveKey('diagnostic_payload');
    expect(app(ModelStore::class)->report($id)['outcome']['algorithmic']['selection']['candidates'][0])->toHaveLength(500000);
});
