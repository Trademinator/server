<?php

namespace App\Domain\Commercial;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class Emergency
{
    public const ACTIONS = [
        'SUSPEND_TRADING' => 403, 'CANCEL_MANAGED_ORDERS' => 403, 'SUSPEND_ACCOUNT' => 403, 'CLOSE_ACCOUNT' => 403,
        'FREEZE_CREDITS' => 403, 'SUSPEND_MARKET' => 403, 'SUSPEND_EXCHANGE' => 403, 'CANCEL_MARKET_ORDERS' => 403,
        'CANCEL_EXCHANGE_ORDERS' => 403, 'DELIST_MARKET' => 410, 'INVALIDATE_INTELLIGENCE' => 409,
        'SUSPEND_RENEWALS' => 403, 'REQUIRE_TERMS_ACCEPTANCE' => 403, 'REQUIRE_PAYMENT_REVIEW' => 403,
        'REVOKE_MARKET_OWNERSHIP' => 409, 'REQUIRE_CLIENT_UPDATE' => 403, 'REQUIRE_RECONCILIATION' => 409,
        'ENTER_MAINTENANCE' => 503, 'INVALIDATE_CACHE' => 409, 'SUSPEND_INSTANCE' => 403,
    ];

    public const REASONS = ['OWNER_SUSPENSION', 'ACCOUNT_COMPROMISED', 'SECURITY_REVIEW', 'TERMS_VIOLATION', 'ABUSIVE_USAGE', 'PAYMENT_FRAUD_SUSPECTED', 'CREDIT_LEDGER_INCONSISTENCY', 'TERMS_UPDATED', 'EXCHANGE_DELISTING', 'EXCHANGE_SHUTDOWN', 'EXCHANGE_MAINTENANCE', 'EXCHANGE_API_FAILURE', 'EXCHANGE_ACCESS_CHANGED', 'EXCHANGE_METADATA_INVALID', 'MARKET_SUSPENDED', 'MARKET_MIGRATION', 'CCXT_COMPATIBILITY_FAILURE', 'CORRUPTED_OHLCV', 'CORRUPTED_MODEL', 'INVALID_PREDICTIONS', 'ALGORITHM_DEFECT', 'MODEL_WITHDRAWN', 'STALE_INTELLIGENCE', 'INCORRECT_MARKET_DATA', 'DECISION_ENGINE_DEFECT', 'CLIENT_VERSION_UNSUPPORTED', 'CLIENT_CRITICAL_DEFECT', 'PROTOCOL_INCOMPATIBLE', 'SERVER_MAINTENANCE', 'SERVER_EMERGENCY', 'DATA_INTEGRITY_FAILURE', 'RECONCILIATION_REQUIRED'];

    public const CANCEL = ['CANCEL_MANAGED_ORDERS', 'CANCEL_EXCHANGE_ORDERS', 'CANCEL_MARKET_ORDERS', 'DELIST_MARKET'];

    public const STATES = ['PENDING', 'DELIVERED', 'EXECUTING', 'PARTIAL', 'FAILED', 'COMPLETED'];

    public static function store()
    {
        return Cache::store(app()->runningUnitTests() ? config('cache.default') : config('commercial.cache_store'));
    }

    public static function cached(string $key, int $ttl, callable $load): mixed
    {
        if (DB::transactionLevel() && ! app()->runningUnitTests()) {
            return $load();
        }
        try {
            $cache = self::store();
            if (($value = $cache->get($key)) !== null) {
                return $value;
            }

            return $cache->lock($key.':lock', 5)->block(1, fn () => $cache->remember($key, $ttl, $load));
        } catch (Throwable) {
            return $load();
        }
    }

    // A committed SQL revision invalidates every earlier Redis namespace, even across outages.
    public static function change(?string $user): void
    {
        DB::table('emergency_config')->where('id', 1)->increment('revision');
        $old = self::version() - 1;
        DB::afterCommit(function () use ($user, $old) {
            try {
                self::store()->forget('commercial:diagnostic-summary');
                self::store()->forget("f2:limits:$old");
                if ($user) {
                    $revision = DB::table('commercial_credit_wallets')->useWritePdo()->where('user_id', $user)->value('revision');
                    if ($revision !== null) {
                        self::store()->forget("commercial:balance:$user:$revision");
                    }
                    foreach (['count', 'rules'] as $part) {
                        self::store()->forget("f2:$part:$old:$user");
                    }
                }
            } catch (Throwable) { /* Old versioned entries are unreachable. */
            }
        });
    }

    public static function issue(?string $user, string $action, string $reason, ?string $actor = null, ?string $exchange = null, ?string $symbol = null, ?string $instance = null, ?int $minutes = null, string $source = 'owner'): string
    {
        return DB::transaction(function () use ($user, $action, $reason, $actor, $exchange, $symbol, $instance, $minutes, $source) {
            if (! isset(self::ACTIONS[$action])) {
                throw new \InvalidArgumentException('Unsupported emergency action.');
            }
            $id = (string) Str::uuid7();
            DB::table('emergency_controls')->insert(['id' => $id, 'user_id' => $user, 'action' => $action, 'reason' => $reason, 'source' => $source, 'actor' => $actor, 'exchange' => $exchange, 'symbol' => $symbol, 'instance_id' => $instance, 'created_at' => now(), 'expires_at' => $minutes ? now()->addMinutes($minutes) : null]);
            if ($user && in_array($action, self::CANCEL, true)) {
                foreach (DB::table('commercial_client_instances')->where('user_id', $user)->pluck('instance_id') as $target) {
                    if (! $instance || $instance === $target) {
                        DB::table('emergency_receipts')->insert(['control_id' => $id, 'user_id' => $user, 'instance_id' => $target, 'state' => 'PENDING', 'updated_at' => now()]);
                    }
                }
            }
            self::change($user);

            return $id;
        });
    }

    private const HOLD_ACTIONS = ['SUSPEND_ACCOUNT', 'SUSPEND_TRADING', 'CANCEL_MANAGED_ORDERS', 'FREEZE_CREDITS', 'SUSPEND_RENEWALS'];

    public static function missingDisputeControls(string $user): array
    {
        $active = DB::table('emergency_controls')->where('user_id', $user)->where('source', 'dispute')
            ->whereNull('released_at')->whereNull('expires_at')->whereNull('instance_id')->whereNull('exchange')->whereNull('symbol')->pluck('action')->all();

        return array_diff(self::HOLD_ACTIONS, $active);
    }

    public static function suspend(string $user, string $reason, string $source): void
    {
        DB::transaction(function () use ($user, $reason, $source) {
            foreach (self::HOLD_ACTIONS as $action) {
                self::issue($user, $action, $reason, source: $source);
            }
        });
    }

    public static function release(string $user, string $source): void
    {
        if (DB::table('emergency_controls')->where('source', $source)->where('user_id', $user)->whereNull('released_at')->update(['released_at' => now()])) {
            self::change($user);
        }
    }

    public static function version(): int
    {
        return (int) DB::table('emergency_config')->useWritePdo()->where('id', 1)->firstOrFail(['revision'])->revision;
    }

    public static function rules(string $user, ?int $version = null): array
    {
        $version ??= self::version();
        $rows = self::cached("f2:rules:$version:$user", 300, fn () => DB::table('emergency_controls')->useWritePdo()
            ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', $user))->whereNull('released_at')
            ->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());

        return array_values(array_filter($rows, fn ($r) => ! $r['expires_at'] || now()->lt($r['expires_at'])));
    }

    public static function matches(array $r, ?string $exchange, ?string $symbol, ?string $instance): bool
    {
        return (! $r['exchange'] || $r['exchange'] === $exchange) && (! $r['symbol'] || $r['symbol'] === $symbol)
            && (! $r['instance_id'] || ! $instance || $r['instance_id'] === $instance);
    }

    public static function blocked(array $rules, ?string $exchange = null, ?string $symbol = null, ?string $instance = null, bool $renew = false): ?array
    {
        foreach ($rules as $r) {
            if (! self::matches($r, $exchange, $symbol, $instance)) {
                continue;
            }
            if (! $renew && in_array($r['action'], ['SUSPEND_RENEWALS', 'FREEZE_CREDITS', 'REQUIRE_PAYMENT_REVIEW'], true)) {
                continue;
            }

            return $r;
        }

        return null;
    }

    public static function frozen(string $user): bool
    {
        return (bool) array_intersect(['FREEZE_CREDITS', 'SUSPEND_ACCOUNT', 'CLOSE_ACCOUNT', 'REQUIRE_PAYMENT_REVIEW'], array_column(self::rules($user), 'action'));
    }

    public static function packet(string $user, ?string $instance, int $version, array $rules): array
    {
        $instructions = [];
        foreach ($rules as $r) {
            if ($r['instance_id'] && $r['instance_id'] !== $instance) {
                continue;
            }
            $instructions[$r['id']] = self::instruction($r);
        }
        if ($instance && Str::isUuid($instance)) {
            foreach (DB::table('emergency_receipts as r')->join('emergency_controls as c', 'c.id', '=', 'r.control_id')
                ->where('r.user_id', $user)->where('r.instance_id', $instance)->where('r.state', '<>', 'COMPLETED')
                ->whereIn('c.action', self::CANCEL)->whereNotNull('c.released_at')->get(['c.*']) as $pending) {
                $instructions[$pending->id] = self::instruction((array) $pending);
            }
        }

        return ['revision' => $version, 'instance_id' => $instance, 'instructions' => array_values($instructions)];
    }

    private static function instruction(array $r): array
    {
        return ['id' => $r['id'], 'action' => $r['action'], 'reason' => $r['reason'], 'exchange' => $r['exchange'], 'symbol' => $r['symbol'], 'issued_at' => $r['created_at'], 'priority' => in_array($r['action'], self::CANCEL, true) ? 0 : 1];
    }
}
