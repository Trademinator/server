<?php

use App\Domain\Operations\ServerOptions;

$option ??= new ServerOptions;

return [
    'enabled' => $option('FEATURES_ENABLED', true),
    'queue' => 'features',
    'queue_chunk_candles' => 1000,
    'coingecko' => [
        'enabled' => $option('COINGECKO_ENABLED', false),
        'api_key' => $option('COINGECKO_API_KEY'),
        'pro' => $option('COINGECKO_PRO', false),
        'max_age_seconds' => (int) $option('COINGECKO_MAX_AGE_SECONDS', 7200),
    ],
];
