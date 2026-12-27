<?php

namespace App\Domain\Commercial;

use Illuminate\Cache\RateLimiter;
use Illuminate\Cache\RedisStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class ClientQuota
{
    public const DEFAULTS = ['general' => 120, 'general_per_market' => 12, 'general_max' => 3600, 'inference' => 30, 'inference_per_market' => 8, 'inference_max' => 1800, 'paper' => 60, 'paper_per_market' => 4, 'paper_max' => 1200, 'settings' => 30, 'heartbeat' => 12, 'ack' => 60, 'report' => 120, 'entitlements' => 12, 'shutdown' => 10, 'emergency_account' => 360];

    public static function limits(int $version): array
    {
        return Emergency::cached("f2:limits:$version", 3600, fn () => (json_decode(DB::table('emergency_config')->useWritePdo()->value('limits') ?? '{}', true, flags: JSON_THROW_ON_ERROR) ?: []) + self::DEFAULTS);
    }

    public static function quota(array $limits, string $group, int $markets): int
    {
        return min($limits[$group.'_max'] ?? PHP_INT_MAX, $limits[$group] + max(0, $markets) * ($limits[$group.'_per_market'] ?? 0));
    }

    public static function check(Request $request, int $version): ?JsonResponse
    {
        $user = $request->user()->getKey();
        $limits = self::limits($version);
        $instance = $request->header('X-Trademinator-Instance') ?? $request->input('instance_id');
        $instance = is_string($instance) && Str::isUuid($instance) ? $instance : 'none';
        $group = match (true) {
            $request->is('*/commercial/emergency', '*/commercial/heartbeat') => 'heartbeat',
            $request->is('*/commercial/ack') => 'ack',
            $request->is('*/commercial/shutdown') => 'shutdown',
            $request->is('*/entitlements') => 'entitlements',
            $request->is('*/reports') && $request->isMethod('post') => 'report',
            $request->is('*/replay/infer', '*/replay/hypothetical', '*/signal-check') => 'inference',
            $request->is('*/paper') && $request->isMethod('post') => 'paper',
            $request->is('*/settings') => 'settings',default => 'general'
        };
        $independent = in_array($group, ['heartbeat', 'ack', 'shutdown', 'report', 'entitlements'], true);
        $markets = $independent ? 0 : Emergency::cached("f2:count:$version:$user", 30, function () use ($user, $version) {
            $rules = Emergency::rules($user, $version);

            return DB::table('commercial_market_access as a')
                ->join('commercial_client_instances as i', function ($join) {
                    $join->on('i.user_id', '=', 'a.user_id')->on('i.instance_id', '=', 'a.instance_id');
                })
                ->where('a.user_id', $user)->where('a.state', 'active')->whereNull('i.stopped_at')
                ->where('i.last_seen_at', '>', now('UTC')->subSeconds(config('commercial.offline_grace_seconds')))
                ->where('a.paid_until', '>', now('UTC'))->whereExists(function ($q) {
                    $q->selectRaw('1')->from('market_subscriptions as s')->join('markets as m', 'm.market_id', '=', 's.market_id')
                        ->join('exchanges as e', 'e.exchange_id', '=', 'm.exchange_id')->whereColumn('a.user_id', 's.user_id')
                        ->where('s.active', true)->whereColumn('a.exchange_class', 'e.class')->whereColumn('a.symbol', 'm.symbol');
                })->get(['a.exchange_class', 'a.symbol', 'a.instance_id'])->reject(fn ($r) => Emergency::blocked($rules, $r->exchange_class, $r->symbol, $r->instance_id))->count();
        });
        $groups = $independent ? ['emergency_account', $group] : array_unique(['general', $group]);
        foreach ($groups as $name) {
            $max = self::quota($limits, $name, $markets);
            $key = $name === 'general' ? 'client-api'.sha1($user) : 'f2:rate:'.$name.':'.$user.($independent && ! in_array($name, ['emergency_account', 'entitlements'], true) ? ':'.$instance : '');
            try {
                $store = Emergency::store();
                if ($store->getStore() instanceof RedisStore) {
                    $redis = $store->getStore();
                    [$used,$ttl] = $redis->connection()->eval("local n=redis.call('INCR',KEYS[1]); if n==1 or redis.call('TTL',KEYS[1])<0 then redis.call('EXPIRE',KEYS[1],60) end; return {n,redis.call('TTL',KEYS[1])}", 1, $redis->getPrefix().$key);
                } else {
                    $rate = new RateLimiter($store);
                    $used = $rate->hit($key, 60);
                    $ttl = $rate->availableIn($key);
                }
            } catch (Throwable) {
                $rate = new RateLimiter(Cache::store('database'));
                $used = $rate->hit($key, 60);
                $ttl = $rate->availableIn($key);
            }
            $ttl = max(1, $ttl);
            $headers = ['X-RateLimit-Limit' => $max, 'X-RateLimit-Remaining' => max(0, $max - $used), 'X-RateLimit-Reset' => time() + $ttl, 'X-RateLimit-Scope' => $name];
            $request->attributes->set('quota_headers', $headers);
            if ($used > $max) {
                return response()->json(['error' => ['code' => 'rate_limited', 'message' => 'Too many requests.'], 'retry_after' => $ttl], 429, ['Retry-After' => $ttl]);
            }
        }

        return null;
    }
}
