<?php

// Bootstrap defaults for migrations and an empty installation. PlatformRegistry
// overlays the database snapshot at runtime, even with cached Laravel config.
return [
    'distributed' => false,
    'roles' => 'web,api,scheduler,worker',
    'rank' => 1,
    'availability' => 'stable',
    'max_seconds' => 60,
    'grade' => 'auto',
    'api_host' => null,
    'rpm' => 'exchange=30,coingecko=20,gdelt=10,kraken-assets=6,stripe=60,paypal=60',
];
