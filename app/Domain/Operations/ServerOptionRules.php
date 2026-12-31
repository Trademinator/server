<?php

namespace App\Domain\Operations;

use Illuminate\Validation\ValidationException;

final class ServerOptionRules
{
    /** Editor bounds only. Migration preserves legacy overrides without rounding or clamping. */
    public static function bounds(string $key, mixed $default): ?array
    {
        if ($key === 'ACTION_SYSLOG_FACILITY' || (! is_int($default) && ! is_float($default))) {
            return null;
        }

        return match ($key) {
            'INTELLIGENCE_MAX_SIGNAL_AGE_PERIODS' => [1, 5],
            'INTELLIGENCE_MAX_SIGNAL_AGE_SECONDS' => [60, 172800],
            'INTELLIGENCE_MAX_MODEL_AGE_DAYS' => [1, 3650],
            'INTELLIGENCE_KNOWLEDGE_WARNING_MINUTES' => [1, 10080],
            'INTELLIGENCE_KNN_MIN_EFFECTIVE_NEIGHBORS' => [1, 1000],
            'INTELLIGENCE_KNN_MAX_DISTANCE' => [0, 100],
            'INTELLIGENCE_OUTCOME_MIN_SUPPORTED_PREDICTIONS' => [5, 1000000],
            'INTELLIGENCE_COINGECKO_MIN_SNAPSHOTS' => [2, 1000000],
            'INTELLIGENCE_COINGECKO_MIN_HOLDOUT' => [1, 100000],
            'INTELLIGENCE_COINGECKO_TREES' => [1, 512],
            'INTELLIGENCE_COINGECKO_DEPTH' => [1, 32],
            'CANDLE_PERIOD_EVALUATION_DAYS', 'HISTORY_BACKFILL_MINIMUM_DAYS' => [1, 3650],
            'CANDLE_PERIOD_FALLBACK_DAYS' => [0, 3650],
            'CANDLE_PERIOD_SHORTER_CONFIRMATION_WINDOWS' => [1, 12],
            'CANDLE_PERIOD_BACKFILL_RETRY_MINUTES', 'CANDLE_PERIOD_NO_CANDIDATE_RETRY_MINUTES' => [1, 10080],
            'CANDLE_PERIOD_SCHEDULED_MARKETS_PER_RUN' => [1, 1000],
            'HISTORY_GAP_EMPTY_ATTEMPTS_BEFORE_UNAVAILABLE' => [1, 100],
            'COINGECKO_MAX_AGE_SECONDS' => [60, 604800],
            'GDELT_HTTP_ATTEMPTS' => [1, 5],
            'GDELT_HTTP_TIMEOUT' => [5, 300],
            'GDELT_DOWNLOAD_TIMEOUT' => [10, 900],
            'GDELT_HTTP_CONNECT_TIMEOUT' => [2, 60],
            'GDELT_MAX_ARCHIVE_BYTES' => [1048576, 268435456],
            'GDELT_MAX_GKG_BYTES' => [4194304, 1073741824],
            'GDELT_RETRY_DELAY_MS' => [0, 60000],
            'ARCHIVE_AFTER_DAYS' => [32, 3650],
            'ARCHIVE_PORTABLE_PART_MAX_UNCOMPRESSED_MB', 'ARCHIVE_PORTABLE_PART_MAX_COMPRESSED_MB' => [4, 1024],
            'ARCHIVE_PORTABLE_LINE_MAX_KB', 'ARCHIVE_PORTABLE_MANIFEST_MAX_KB' => [64, 65536],
            'ARCHIVE_PORTABLE_RETENTION_HOURS' => [1, 8760],
            'ARCHIVE_PORTABLE_MAX_PARTS' => [1, 100000],
            'ACCESS_STATISTICS_RETENTION_DAYS' => [1, 3650],
            'CLIENT_API_RESPONSE_TTL_SECONDS', 'CLIENT_API_STATE_MAX_AGE_SECONDS' => [5, 3600],
            'CLIENT_API_MAX_KEYS' => [1, 100],
            'CLIENT_DEFAULT_PAPER_SLIPPAGE_BPS' => [0, 9999.9999],
            'CLIENT_DEFAULT_MAX_SIGNAL_DRIFT_BPS' => [0.0001, 10000],
            'NEWS_BATCH' => [1, 4096],
            'NEWS_BENCHMARK_MB' => [16, 65536],
            'TICKER_HISTORY_CACHE_TTL_SECONDS' => [1, 86400],
            'TICKER_HISTORY_CACHE_MAX_ROWS' => [1, 1000000],
            default => [0, 1],
        };
    }

    public static function decimal(string $key, mixed $default): bool
    {
        return is_float($default) || str_ends_with($key, '_BPS');
    }

    public static function choices(string $key, mixed $default): array
    {
        if (is_bool($default) || $key === 'REVERSE_PROXY_ENABLED') {
            return ['true', 'false'];
        }

        return match ($key) {
            'NEWS_MODE' => ['off', 'observe', 'shadow', 'paper', 'live'],
            'INTELLIGENCE_SCHEMA' => ['core', 'technical', 'enhanced', 'full'],
            'ACTION_SYSLOG_FACILITY' => ['local0', 'local1', 'local2', 'local3', 'local4', 'local5', 'local6', 'local7', 'user', 'daemon', 'syslog', 'auth', 'authpriv', 'cron', 'mail', 'news', 'lpr', 'uucp', 'kern', 'ftp'],
            'COMMERCIAL_CACHE_STORE' => config('platform.distributed') ? ['redis'] : array_keys(config('cache.stores')),
            'TICKER_HISTORY_CACHE_STORE' => array_keys(config('cache.stores')),
            default => [],
        };
    }

    public static function pattern(string $key): ?string
    {
        return match ($key) {
            'ACTION_SYSLOG_IDENT' => '[A-Za-z0-9_][A-Za-z0-9_.\-]{0,63}',
            'CLIENT_PAPER_INITIAL_QUOTE' => '(?:0|[1-9][0-9]{0,14})(?:\.[0-9]{1,24})?',
            'OWNER_UUID' => '[a-fA-F0-9]{8}(?:-[a-fA-F0-9]{4}){3}-[a-fA-F0-9]{12}',
            'OWNER_QUEUE_CONNECTIONS' => '[A-Za-z0-9_\-]+(?:,\s*[A-Za-z0-9_\-]+)*',
            'COINGECKO_API_KEY' => '[A-Za-z0-9_.\-]{8,256}',
            default => null,
        };
    }

    public static function checkRelations(string $key, array $values): void
    {
        foreach ([
            ['CANDLE_PERIOD_SHORTER_REENTRY_FLAT_RATIO', 'CANDLE_PERIOD_MAX_TRUE_FLAT_RATIO'],
            ['INTELLIGENCE_COINGECKO_MIN_HOLDOUT', 'INTELLIGENCE_COINGECKO_MIN_SNAPSHOTS', 1, true],
            ['GDELT_HTTP_CONNECT_TIMEOUT', 'GDELT_HTTP_TIMEOUT'],
            ['GDELT_HTTP_CONNECT_TIMEOUT', 'GDELT_DOWNLOAD_TIMEOUT'],
            ['ARCHIVE_PORTABLE_LINE_MAX_KB', 'ARCHIVE_PORTABLE_PART_MAX_UNCOMPRESSED_MB', 1024],
        ] as $rule) {
            [$left, $right] = $rule;
            if ($key !== $left && $key !== $right) {
                continue;
            }
            $factor = $rule[2] ?? 1;
            $strict = $rule[3] ?? false;
            $limit = (float) $values[$right] * $factor;
            if ($values[$left] > $limit || ($strict && $values[$left] == $limit)) {
                $op = $strict ? 'less than' : 'at most';
                throw ValidationException::withMessages(['value' => "$left must be $op $limit given $right."]);
            }
        }
    }
}
