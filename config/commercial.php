<?php

return [
    'fallback_switch_seconds' => 86400,
    'cache_store' => env('COMMERCIAL_CACHE_STORE', 'redis'),
    'heartbeat_seconds' => 900,
    'offline_grace_seconds' => 3600,
    'activation_bonus_window_seconds' => 86400,
];
