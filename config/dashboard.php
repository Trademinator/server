<?php

use App\Domain\Operations\ServerOptions;

$option ??= new ServerOptions;

return [
    'signals_enabled' => $option('DASHBOARD_SIGNALS_ENABLED', true),
    'discovery_enabled' => $option('DASHBOARD_DISCOVERY_ENABLED', true),
    'discovery_limit' => 12,
    'discovery_max_age_seconds' => 7200,
    'page_size' => 12,
    'chart_page_size' => 90,
];
