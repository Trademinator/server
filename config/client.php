<?php

use App\Domain\Operations\ServerOptions;

$option ??= new ServerOptions;

return [
    'enabled' => $option('CLIENT_API_ENABLED', true),
    'response_ttl_seconds' => max(5, (int) $option('CLIENT_API_RESPONSE_TTL_SECONDS', 30)),
    'state_max_age_seconds' => max(5, (int) $option('CLIENT_API_STATE_MAX_AGE_SECONDS', 30)),
    'max_keys' => max(1, (int) $option('CLIENT_API_MAX_KEYS', 10)),
    'default_paper_quote' => $option('CLIENT_PAPER_INITIAL_QUOTE', '10000'),
    'default_paper_slippage_bps' => max(0.0, min(9999.9999, (float) $option('CLIENT_DEFAULT_PAPER_SLIPPAGE_BPS', 10))),
    'default_max_signal_drift_bps' => max(0.0001, min(10000.0, (float) $option('CLIENT_DEFAULT_MAX_SIGNAL_DRIFT_BPS', 100))),
];
