<?php

use App\Domain\Operations\ServerOptions;

$option ??= new ServerOptions;

return [
    'history_cache' => [
        'enabled' => (bool) $option('TICKER_HISTORY_CACHE_ENABLED', true),
        'store' => $option('TICKER_HISTORY_CACHE_STORE', $option->cache ?? env('CACHE_STORE', 'redis')),
        'ttl_seconds' => max(1, (int) $option('TICKER_HISTORY_CACHE_TTL_SECONDS', 30)),
        'max_rows' => max(1, (int) $option('TICKER_HISTORY_CACHE_MAX_ROWS', 2000)),
    ],
];
