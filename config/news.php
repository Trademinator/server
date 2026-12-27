<?php

$mode = env('NEWS_MODE', 'off');

return [
    // off, observe, shadow, paper, live. A pilot requires an explicit subscription UUID.
    'mode' => in_array($mode, ['observe', 'shadow', 'paper', 'live'], true) ? $mode : 'off',
    'pilots' => array_values(array_filter(array_map('trim', explode(',', (string) env('NEWS_PILOTS', ''))))),
    'downloads' => env('NEWS_DOWNLOADS', false) === true,
    'partial_history' => env('NEWS_PARTIAL_HISTORY', false) === true,
    'inactive' => env('NEWS_INACTIVE', false) === true,
    'benchmark_mb' => (int) env('NEWS_BENCHMARK_MB', 512),
    'batch' => (int) env('NEWS_BATCH', 32),
    'baseline' => env('NEWS_BASELINE', false) === true,
];
