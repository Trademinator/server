<?php

use App\Domain\Operations\ServerOptions;

$option ??= new ServerOptions;

return [
    'fallback_switch_seconds' => 86400,
    'cache_store' => $option('COMMERCIAL_CACHE_STORE', 'redis'),
    'heartbeat_seconds' => 900,
    'offline_grace_seconds' => 3600,
    'activation_bonus_window_seconds' => 86400,
];
