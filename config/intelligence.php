<?php

use App\Domain\Intelligence\TrainingRuntime;
use App\Domain\Operations\ServerOptions;

$option ??= new ServerOptions;

$algorithmSeconds = 1800;

$settings = [
    'enabled' => $option('INTELLIGENCE_ENABLED', true),
    'path' => $option('INTELLIGENCE_PATH', storage_path('app/private/intelligence')),
    'queue' => 'intelligence',
    'job_timeout' => 0,
    'signals' => [
        'queue' => 'signals',
        'connection' => ($option->queue ?? env('QUEUE_CONNECTION', 'database')) === 'redis' ? 'redis-signals' : null,
    ],
    'tournament' => [
        'queue' => 'tournament',
        'connection' => ($option->queue ?? env('QUEUE_CONNECTION', 'database')) === 'redis' ? 'redis-tournament' : null,
    ],
    'schema' => $option('INTELLIGENCE_SCHEMA', 'core'),
    // Optional code-owned definition classes. Built-ins are always registered.
    // Registration does not grant production permission.
    'algorithm_definitions' => [],
    // Independent production target slots. Only the qualified weighted KNN
    // implementation is enabled until the learner registry and tournament gates.
    // Optional settings override only the target's local evidence/K-search parameters.
    'targets' => [
        'outcome' => ['algorithm' => $option('INTELLIGENCE_OUTCOME_ALGORITHM', 'weighted_knn'), 'settings' => []],
        'action' => ['algorithm' => $option('INTELLIGENCE_ACTION_ALGORITHM', 'weighted_knn'), 'settings' => []],
    ],
    // Previous full-context fallback is retired: CoinGecko never enters Core/Technical KNN.
    'context_fallback' => 'none',
    'technical_fallback' => (bool) $option('INTELLIGENCE_TECHNICAL_FALLBACK', true),
    // Bootstrap/fallback depth only. Each dataset replaces this with H derived from Action pivot frequencies.
    'horizon' => 12,
    'lookback' => 20,
    // Statistical minimum for H; intentionally not environment-configurable.
    'min_horizon_distance_observations' => 30,
    // Fresh allowance for one algorithm/parameter run, not the whole pipeline.
    'max_seconds' => $algorithmSeconds,
    // Refresh interval and candidate deadline. Active models remain available. Production training retains all available eligible history.
    'max_model_age_days' => (int) $option('INTELLIGENCE_MAX_MODEL_AGE_DAYS', 14),
    'knowledge_warning_minutes' => max(1, (int) $option('INTELLIGENCE_KNOWLEDGE_WARNING_MINUTES', 30)),
    'adaptive_signal_expiry' => $option('INTELLIGENCE_ADAPTIVE_SIGNAL_EXPIRY', false),
    'max_signal_age_periods' => (int) $option('INTELLIGENCE_MAX_SIGNAL_AGE_PERIODS', 2),
    'max_signal_age_seconds' => max(60, (int) $option('INTELLIGENCE_MAX_SIGNAL_AGE_SECONDS', 86400)),
    'knn' => [
        'min_train_size' => 250, // Validation warmup only; all eligible history is retained.
        'test_size' => 100,
        'gap' => 0,
        'k_cap' => 65,
        'max_distance' => (float) $option('INTELLIGENCE_KNN_MAX_DISTANCE', 0.25),
        'min_effective_neighbors' => (float) $option('INTELLIGENCE_KNN_MIN_EFFECTIVE_NEIGHBORS', 3.0),
        'min_confidence' => (float) $option('INTELLIGENCE_KNN_MIN_CONFIDENCE', 0.6),
        'min_validation_rows' => 50,
        // An absence of opportunities/evidence is UNKNOWN, never a quality failure.
        'min_directional_opportunities' => 5,
        'min_directional_predictions' => 5,
        'min_semantic_precision' => 0.55,
        'min_directional_wilson_lower' => 0.55,
        'min_directional_baseline_lift' => 0.02,
        'max_contradiction_rate' => 0.05,
        // Legacy diagnostic setting: Action directional coverage is no longer a hard gate.
        'min_coverage' => 0.01,
    ],
    'outcome' => [
        // Five-class Outcome quality gates. These are intentionally separate from Action KNN.
        'min_macro_f1' => min(1.0, max(0.0, (float) $option('INTELLIGENCE_OUTCOME_MIN_MACRO_F1', 0.20))),
        'min_baseline_improvement' => min(1.0, max(0.0, (float) $option('INTELLIGENCE_OUTCOME_MIN_BASELINE_IMPROVEMENT', 0.02))),
        'min_supported_predictions' => max(5, (int) $option('INTELLIGENCE_OUTCOME_MIN_SUPPORTED_PREDICTIONS', 25)),
        'min_coverage' => min(1.0, max(0.0, (float) $option('INTELLIGENCE_OUTCOME_MIN_COVERAGE', 0.01))),
    ],
    // Separate optional Random Forest advisor. Never appended to KNN vectors.
    'coingecko_insight' => [
        'enabled' => $option('INTELLIGENCE_COINGECKO_INSIGHT_ENABLED', false),
        // Shadow-mode by default until paired Core + advisor validation.
        'influence_enabled' => $option('INTELLIGENCE_COINGECKO_INFLUENCE_ENABLED', false),
        'max_weight' => (float) $option('INTELLIGENCE_COINGECKO_MAX_WEIGHT', 0.15),
        'min_snapshots' => (int) $option('INTELLIGENCE_COINGECKO_MIN_SNAPSHOTS', 192),
        'min_holdout' => (int) $option('INTELLIGENCE_COINGECKO_MIN_HOLDOUT', 32),
        'min_f1_improvement' => (float) $option('INTELLIGENCE_COINGECKO_MIN_F1_IMPROVEMENT', 0.02),
        'trees' => (int) $option('INTELLIGENCE_COINGECKO_TREES', 24),
        'depth' => (int) $option('INTELLIGENCE_COINGECKO_DEPTH', 6),
    ],
    'patterns' => [
        'enabled' => true,
        'as_knn_features' => false, // Informational only; never appended to KNN vectors.
        'min_samples' => 100,
        'min_block_rows' => 15,
        'trees' => 50,
        'k' => 9,
    ],
];

$settings['job_timeout'] = TrainingRuntime::limits(
    $settings,
    require __DIR__.'/lead_lag.php',
    require __DIR__.'/human_training.php',
    require __DIR__.'/research.php',
)['job_timeout'];

return $settings;
