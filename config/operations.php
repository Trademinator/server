<?php

use App\Domain\Operations\ServerOptions;

$option ??= new ServerOptions;

$trustedProxies = array_values(array_filter(array_map('trim', explode(',', (string) $option('TRUSTED_PROXIES', '')))));
$reverseProxySetting = $option('REVERSE_PROXY_ENABLED');
$reverseProxyEnabled = $reverseProxySetting === null
    ? $trustedProxies !== []
    : filter_var($reverseProxySetting, FILTER_VALIDATE_BOOL);

return [
    'owner_uuid' => $option('OWNER_UUID'),
    'owner_uuids' => array_values(array_filter(array_map('trim', explode(',', (string) $option('OWNER_UUIDS', ''))))),
    'queue_backlog_connections' => array_values(array_filter(array_map('trim', explode(',', (string) $option('OWNER_QUEUE_CONNECTIONS', ''))))),
    'syslog_enabled' => (bool) $option('ACTION_SYSLOG_ENABLED', true),
    'syslog_ident' => $option('ACTION_SYSLOG_IDENT', 'trademinator'),
    'syslog_facility' => $option('ACTION_SYSLOG_FACILITY', LOG_LOCAL0),
    'access_enabled' => (bool) $option('ACCESS_STATISTICS_ENABLED', true),
    'retention_days' => max(1, (int) $option('ACCESS_STATISTICS_RETENTION_DAYS', 90)),
    'geoip_database' => $option('GEOIP_DATABASE_PATH', storage_path('app/private/GeoLite2-City.mmdb')),
    'reverse_proxy_enabled' => $reverseProxyEnabled,
    'trusted_proxies' => $trustedProxies,
];
