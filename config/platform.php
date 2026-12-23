<?php

return [
    'distributed' => env('PLATFORM_DISTRIBUTED', false),
    'roles' => env('PLATFORM_ROLES', 'web,api,scheduler,worker'),
    'queues' => env('PLATFORM_QUEUES'),
    'rank' => env('PLATFORM_SCHEDULER_RANK', 1),
    'availability' => env('PLATFORM_AVAILABILITY', 'stable'),
    'max_seconds' => env('PLATFORM_MAX_SECONDS', 60),
    'grade' => env('PLATFORM_CAPACITY', 'auto'),
    'api_host' => env('PLATFORM_API_HOST'),
    'rpm' => env('PLATFORM_RPM', 'exchange=30,coingecko=20,gdelt=10,kraken-assets=6,stripe=60,paypal=60'),
];
