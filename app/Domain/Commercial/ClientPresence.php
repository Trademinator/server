<?php

namespace App\Domain\Commercial;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

final class ClientPresence
{
    public function validate(string $instanceId): void
    {
        if (! Str::isUuid($instanceId)) {
            throw new InvalidArgumentException('A persistent Client instance UUID is required.');
        }
    }

    /** Caller holds the user lock. Only explicit claims may start a stopped instance. */
    public function start(User $user, string $instanceId): void
    {
        $this->validate($instanceId);
        $now = CarbonImmutable::now('UTC');
        DB::table('commercial_client_instances')->updateOrInsert(
            ['user_id' => $user->getKey(), 'instance_id' => $instanceId],
            ['last_seen_at' => $now, 'stopped_at' => null],
        );
        $this->cacheAfterCommit($user->getKey(), $instanceId, $now);
    }

    /** Generic authenticated activity never creates or restarts an instance. */
    public function touch(User $user, string $instanceId): void
    {
        $this->validate($instanceId);
        DB::transaction(function () use ($user, $instanceId): void {
            DB::table('users')->where('user_id', $user->getKey())->lockForUpdate()->firstOrFail();
            $now = CarbonImmutable::now('UTC');
            $prior = DB::table('commercial_client_instances')->where('user_id', $user->getKey())->where('instance_id', $instanceId)->first();
            if ($prior && ! $this->online($prior, $now)) {
                DB::table('commercial_market_access')->where('user_id', $user->getKey())->where('instance_id', $instanceId)->update(['updated_at' => $now]);
            }
            $changed = DB::table('commercial_client_instances')->where('user_id', $user->getKey())
                ->where('instance_id', $instanceId)->whereNull('stopped_at')->update(['last_seen_at' => $now]);
            if ($changed) {
                $this->cacheAfterCommit($user->getKey(), $instanceId, $now);
            }
        }, 5);
    }

    public function online(?object $instance, CarbonImmutable $now): bool
    {
        return $instance !== null && $instance->stopped_at === null
            && CarbonImmutable::parse($instance->last_seen_at, 'UTC')->addSeconds((int) config('commercial.offline_grace_seconds'))->gt($now);
    }

    /** Database presence is the recovery checkpoint; Redis never decides financial ownership. */
    private function cacheAfterCommit(string $userId, string $instanceId, CarbonImmutable $seen): void
    {
        DB::afterCommit(function () use ($userId, $instanceId, $seen): void {
            try {
                Cache::store(config('commercial.cache_store'))->put(
                    'commercial:presence:'.$userId.':'.$instanceId, $seen->toIso8601ZuluString(),
                    $seen->addSeconds((int) config('commercial.offline_grace_seconds')),
                );
            } catch (Throwable $error) {
                report($error);
            }
        });
    }
}
