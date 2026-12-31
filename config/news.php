<?php

use App\Domain\Operations\ServerOptions;

$option ??= new ServerOptions;

$mode = $option('NEWS_MODE', 'off');

return [
    // off, observe, shadow, paper, live. A pilot requires an explicit subscription UUID.
    'mode' => in_array($mode, ['observe', 'shadow', 'paper', 'live'], true) ? $mode : 'off',
    'pilots' => array_values(array_filter(array_map('trim', explode(',', (string) $option('NEWS_PILOTS', ''))))),
    'downloads' => $option('NEWS_DOWNLOADS', false) === true,
    'partial_history' => $option('NEWS_PARTIAL_HISTORY', false) === true,
    'inactive' => $option('NEWS_INACTIVE', false) === true,
    'benchmark_mb' => (int) $option('NEWS_BENCHMARK_MB', 512),
    'batch' => (int) $option('NEWS_BATCH', 32),
    'baseline' => $option('NEWS_BASELINE', false) === true,
];
