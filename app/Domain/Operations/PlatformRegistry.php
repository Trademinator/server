<?php

namespace App\Domain\Operations;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

final class PlatformRegistry
{
    public const KEY = 'm8:platform:registry:v2';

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
            $data = ['training' => $training, 'nodes' => $nodes, 'workers' => $workers, 'revision' => (int) $settings->revision, 'rpm' => $settings->rpm, 'api_host' => $settings->api_host];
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
        TrainingSettings::apply($state['training']);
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
            $this->invalidate($row->hostname);
        }, 3);
    }

    public function updateTraining(array $values, int $revision): void
    {
        TrainingSettings::limits($values);
        DB::transaction(function () use ($values, $revision) {
            $settings = DB::table('platform_settings')->lockForUpdate()->find(1);
            abort_unless((int) $settings->revision === $revision, 409, 'Refresh the training settings before saving.');
            DB::table('platform_settings')->where('id', 1)->update(['training_limits' => json_encode($values, JSON_THROW_ON_ERROR)]);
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
