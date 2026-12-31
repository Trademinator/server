<?php

namespace App\Domain\Operations;

use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class PlatformRegistry
{
    public const KEY = 'm8:platform:registry:v4';

    public const ROLES = ['web', 'api', 'scheduler', 'worker'];

    private function redis()
    {
        return config('queue.default') === 'redis' ? app('redis')->connection() : null;
    }

    public function snapshot(bool $fresh = false): array
    {
        $redis = $fresh ? null : $this->redis();
        $cached = $redis?->get(self::KEY);
        if (is_string($cached)) {
            return json_decode($cached, true, flags: JSON_THROW_ON_ERROR);
        }

        return $this->readSnapshot($redis);
    }

    private function readSnapshot(?Connection $redis): array
    {
        return DB::transaction(function () use ($redis) {
            $settings = DB::table('platform_settings')->useWritePdo()->sharedLock()->find(1);
            if (! $settings) {
                throw new RuntimeException('Missing platform settings.');
            }
            $nodes = [];
            $workers = 0;
            foreach (DB::table('platform_nodes')->useWritePdo()->whereNotNull('registered_at')->orderBy('hostname')->get() as $row) {
                $nodes[$row->hostname] = (array) $row;
                $workers += (int) in_array('worker', explode(',', $row->roles), true);
            }
            $training = json_decode($settings->training_limits, true, flags: JSON_THROW_ON_ERROR);
            $policy = json_decode($settings->worker_policy, true, flags: JSON_THROW_ON_ERROR);
            $data = ['server_options' => $settings->server_options, 'policy' => $policy, 'training' => $training, 'nodes' => $nodes, 'workers' => $workers, 'revision' => (int) $settings->revision, 'rpm' => $settings->rpm, 'api_host' => $settings->api_host];
            if ($redis && ! $redis->setex(self::KEY, 3600, json_encode($data, JSON_THROW_ON_ERROR))) {
                throw new RuntimeException('Cannot cache platform registry.');
            }

            return $data;
        });
    }

    public function load(bool $join = false): void
    {
        $host = app(PlatformNode::class)->hostname();
        $state = $this->snapshot();
        if ($join && ! isset($state['nodes'][$host])) {
            $this->register($host);
            $state = $this->snapshot();
        }
        ServerOptions::apply($state['server_options']);
        TrainingSettings::apply($state['training']);
        WorkerPolicy::apply($state['policy'], $host);
        if (isset($state['policy']['news_baseline'])) {
            $this->applyNewsBaseline($state['policy']['news_baseline']);
        }
        $node = $state['nodes'][$host] ?? null;
        config([
            'platform.distributed' => $state['workers'] > 1,
            'platform.roles' => $node['roles'] ?? ($state['nodes'] ? '' : implode(',', self::ROLES)),
            'platform.rank' => $node['scheduler_rank'] ?? ($state['nodes'] ? null : 1),
            'platform.grade' => $node['grade'] ?? 'auto',
            'platform.availability' => $node['availability'] ?? 'stable',
            'platform.max_seconds' => $node['max_seconds'] ?? 60,
            'platform.rpm' => $state['rpm'],
            'platform.api_host' => $state['api_host'],
            'platform.registered' => $node !== null,
            'platform.revision' => $state['revision'],
        ]);
    }

    // All writers take the singleton lock first, including concurrent first polls.
    public function register(string $host): void
    {
        DB::transaction(function () use ($host) {
            DB::table('platform_settings')->lockForUpdate()->find(1);
            $row = DB::table('platform_nodes')->where('hostname', $host)->first();
            if ($row?->registered_at !== null) {
                return;
            }
            $first = ! DB::table('platform_nodes')->whereNotNull('registered_at')->exists();
            $roles = $row->roles ?? ($first ? implode(',', self::ROLES) : 'worker');
            DB::table('platform_nodes')->updateOrInsert(['hostname' => $host], [
                'roles' => $roles, 'registered_at' => now(), 'scheduler_rank' => $this->rank(explode(',', $roles), null),
            ]);
            DB::table('worker_queue_roles')->insertOrIgnore(['hostname' => $host, 'queues' => json_encode($first ? array_keys(WorkerQueueRoles::pools()) : [], JSON_THROW_ON_ERROR), 'updated_at' => now()]);
            self::audit('register', $host, $row, DB::table('platform_nodes')->where('hostname', $host)->first());
            $this->invalidate($host);
        }, 3);
    }

    private function rank(array $roles, ?int $current): ?int
    {
        if (! in_array('scheduler', $roles, true)) {
            return null;
        }
        if ($current !== null) {
            return $current;
        }
        $taken = DB::table('platform_nodes')->whereNotNull('scheduler_rank')->pluck('scheduler_rank')->all();

        return array_values(array_diff([1, 2, 3], $taken))[0] ?? throw ValidationException::withMessages(['roles' => 'All three scheduler ranks are occupied.']);
    }

    public function update(array $data): void
    {
        DB::transaction(function () use ($data) {
            $settings = DB::table('platform_settings')->lockForUpdate()->find(1);
            abort_unless((int) $settings->revision === (int) $data['revision'], 409, 'Refresh the node list before saving.');
            $row = DB::table('platform_nodes')->whereNotNull('registered_at')->where('hostname', $data['host'])->first();
            abort_unless($row, 404);
            $roles = $data['roles'];
            if ($data['availability'] === 'intermittent' && in_array('scheduler', $roles, true)) {
                throw ValidationException::withMessages(['roles' => 'A scheduler must have stable availability.']);
            }
            $rank = $this->rank($roles, $row->scheduler_rank);
            DB::table('platform_nodes')->where('hostname', $row->hostname)->update([
                'roles' => implode(',', $roles), 'scheduler_rank' => $rank, 'availability' => $data['availability'],
                'max_seconds' => $data['max_seconds'], 'grade' => $data['grade'],
            ]);
            $active = DB::table('platform_nodes')->whereNotNull('registered_at');
            if ($row->scheduler_rank == 1 && $rank === null) {
                $next = (clone $active)->whereNotNull('scheduler_rank')->orderBy('scheduler_rank')->first();
                if (! $next) {
                    throw ValidationException::withMessages(['roles' => 'Assign another scheduler first.']);
                }
                DB::table('platform_nodes')->where('hostname', $next->hostname)->update(['scheduler_rank' => 1]);
            }
            $all = $active->pluck('roles')->flatMap(fn ($value) => explode(',', $value))->all();
            foreach (['web', 'api', 'worker'] as $required) {
                if (! in_array($required, $all, true) && in_array($required, explode(',', $row->roles), true)) {
                    throw ValidationException::withMessages(['roles' => "Keep at least one $required node."]);
                }
            }
            self::audit('profile', $row->hostname, $row, DB::table('platform_nodes')->where('hostname', $row->hostname)->first());
            if (isset($next)) {
                self::audit('promote', $next->hostname, $next, DB::table('platform_nodes')->where('hostname', $next->hostname)->first());
            }
            $this->invalidate($row->hostname);
        }, 3);
    }

    public function updateServerOption(string $key, mixed $value, bool $reset, int $revision, ?string $actor): void
    {
        DB::transaction(function () use ($key, $value, $reset, $revision, $actor): void {
            $row = DB::table('platform_settings')->lockForUpdate()->find(1);
            abort_unless((int) $row->revision === $revision, 409, 'Reload the settings before saving.');
            $before = ServerOptions::open($row->server_options);
            $policy = json_decode($row->worker_policy, true, flags: JSON_THROW_ON_ERROR);
            $after = ServerOptionEditor::change($before, $key, $value, $reset, $actor, $policy);

            if ($before === $after) {
                return;
            }
            DB::table('platform_settings')->where('id', 1)->update(['server_options' => ServerOptions::seal($after)]);
            self::audit('server_option', null, ['name' => $key, 'overridden' => array_key_exists($key, $before)],
                ['name' => $key, 'overridden' => ! $reset]);
            $this->invalidate();
        }, 3);
    }

    public function updateTraining(array $values, int $revision): void
    {
        TrainingSettings::limits($values);
        DB::transaction(function () use ($values, $revision) {
            $settings = DB::table('platform_settings')->lockForUpdate()->find(1);
            abort_unless((int) $settings->revision === $revision, 409, 'Refresh the training settings before saving.');
            $policy = json_decode($settings->worker_policy, true, flags: JSON_THROW_ON_ERROR);
            $retry = TrainingSettings::limits($values)['redis_retry_after'];
            foreach ($policy['pools'] as $name => $pool) {
                if (WorkerPolicy::connection($name) === 'redis' && $retry < $pool['timeout'] + 300) {
                    throw ValidationException::withMessages(['timeout' => "Shorten the $name fallback timeout first."]);
                }
            }
            self::audit('training', null, json_decode($settings->training_limits, true), $values);
            DB::table('platform_settings')->where('id', 1)->update(['training_limits' => json_encode($values, JSON_THROW_ON_ERROR)]);
            $this->invalidate();
        }, 3);
    }

    private function applyNewsBaseline(array $setting): void
    {
        config(['news.baseline' => $setting['enabled'], 'news.baseline_since' => $setting['since'], 'news.baseline_managed' => true]);
    }

    public function setNewsBaseline(bool $enabled): void
    {
        if ($enabled && config('news.mode') !== 'off') {
            throw ValidationException::withMessages(['baseline' => 'Start the baseline while News is off.']);
        }

        $setting = DB::transaction(function () use ($enabled): array {
            $row = DB::table('platform_settings')->lockForUpdate()->find(1);
            $policy = json_decode($row->worker_policy, true, flags: JSON_THROW_ON_ERROR);
            $previous = $policy['news_baseline'] ?? null;
            if (($previous['enabled'] ?? null) === $enabled) {
                return $previous;
            }
            $setting = ['enabled' => $enabled, 'since' => $enabled ? now()->timestamp : null];
            $policy['news_baseline'] = $setting;
            DB::table('platform_settings')->where('id', 1)->update(['worker_policy' => json_encode($policy, JSON_THROW_ON_ERROR)]);
            self::audit('news_baseline', null, $previous, $setting);

            return $setting;
        }, 3);

        // Refresh under the registry's shared lock without invalidating active queue claims.
        if ($redis = $this->redis()) {
            $setting = $this->readSnapshot($redis)['policy']['news_baseline'];
        }
        $this->applyNewsBaseline($setting);
    }

    public static function audit(string $operation, ?string $host, mixed $before, mixed $after): void
    {
        DB::table('worker_policy_changes')->insert([
            'operation' => $operation, 'hostname' => $host,
            'actor' => app()->resolved('auth') ? auth()->id() : null,
            'previous' => json_encode($before, JSON_THROW_ON_ERROR),
            'current_value' => json_encode($after, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }

    public function savePolicy(array $input, int $revision, ?string $host = null, bool $import = false): void
    {
        DB::transaction(function () use ($input, $revision, $host, $import) {
            $row = DB::table('platform_settings')->lockForUpdate()->find(1);
            abort_unless((int) $row->revision === $revision, 409, 'Settings changed. Reload before saving.');
            $policy = json_decode($row->worker_policy, true, flags: JSON_THROW_ON_ERROR);
            if ($host === null) {
                $before = $policy;
                $policy = WorkerPolicy::global($input, $policy['archive_read_rows']) + $policy;
                self::audit('policy', null, $before, $policy);
            } else {
                if (! $import) {
                    abort_unless(DB::table('platform_nodes')->where('hostname', $host)->whereNotNull('registered_at')->exists(), 404);
                } else {
                    abort_unless($host === app(PlatformNode::class)->hostname(), 403);
                }
                $before = $policy['hosts'][$host] ?? null;
                $policy['hosts'][$host] = WorkerPolicy::resources($input);
                self::audit($import ? 'import' : 'resources', $host, $before, $policy['hosts'][$host]);
            }
            DB::table('platform_settings')->where('id', 1)->update(['worker_policy' => json_encode($policy, JSON_THROW_ON_ERROR)]);
            $this->invalidate();
        }, 3);
    }

    private function invalidate(?string $host = null): void
    {
        DB::table('platform_settings')->where('id', 1)->increment('revision');
        $redis = $this->redis();
        $keys = [self::KEY];
        if ($host !== null) {
            $keys[] = app(WorkerQueueRoles::class)->key($host);
        }
        if ($redis && ! is_int($redis->del(...$keys))) {
            throw new RuntimeException('Cannot invalidate platform settings.');
        }
    }
}
