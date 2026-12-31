<?php

use App\Domain\Operations\ServerOptions;

$option ??= new ServerOptions;

return [
    // The algorithm version is owned by CandlePeriodReevaluation::VERSION.
    'periods' => ['1m', '3m', '5m', '15m', '30m', '1h', '4h', '1d'],
    'quality_threshold' => $option('CANDLE_PERIOD_QUALITY_THRESHOLD', 0.7),
    'minimum_coverage' => $option('CANDLE_PERIOD_MINIMUM_COVERAGE', 0.8),
    'evaluation_days' => $option('CANDLE_PERIOD_EVALUATION_DAYS', 60),
    // Additional days, so the default fallback evaluates 90 days in total.
    'fallback_days' => $option('CANDLE_PERIOD_FALLBACK_DAYS', 30),
    'minimum_action_ratio' => $option('CANDLE_PERIOD_MINIMUM_ACTION_RATIO', 0.02),
    // Hard cap on O=H=L=C candles, regardless of the blended quality score.
    'max_true_flat_ratio' => $option('CANDLE_PERIOD_MAX_TRUE_FLAT_RATIO', 0.10),
    'recent_flat_days' => 7,
    'reevaluation_hours' => 24,
    // Stricter cap and non-overlapping historical windows when moving to a shorter period.
    'shorter_reentry_flat_ratio' => $option('CANDLE_PERIOD_SHORTER_REENTRY_FLAT_RATIO', 0.05),
    'shorter_confirmation_windows' => $option('CANDLE_PERIOD_SHORTER_CONFIRMATION_WINDOWS', 2),
    'backfill_retry_minutes' => $option('CANDLE_PERIOD_BACKFILL_RETRY_MINUTES', 15),
    'no_candidate_retry_minutes' => $option('CANDLE_PERIOD_NO_CANDIDATE_RETRY_MINUTES', 360),
    'scheduled_markets_per_run' => $option('CANDLE_PERIOD_SCHEDULED_MARKETS_PER_RUN', 10),
];
