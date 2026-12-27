<?php

namespace App\Console\Commands;

use App\Domain\News\WorkerMetrics;
use App\Domain\Operations\MachineResources;
use App\Domain\Operations\PlatformNode;
use App\Domain\Operations\PlatformRegistry;
use App\Domain\Operations\PlatformRelease;
use App\Domain\Operations\WorkerCapacity;
use App\Domain\Operations\WorkerPolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;

final class NodeRun extends Command
{
    protected $signature = 'trademinator:node-run {--preview : Show the plan without joining or starting jobs} {--import-cron : Import local process limits from the old system cron without joining}';

    protected $description = 'Run one scheduler and worker launch cycle from the shared node settings';

    public function handle(PlatformNode $node, PlatformRegistry $registry, PlatformRelease $release): int
    {
        $host = $node->hostname();
        $revision = (int) config('platform.revision');
        if (! $revision || ! config('platform.pools') || ! config('platform.worker_resources')) {
            throw new RuntimeException('Shared worker settings are unavailable.');
        }
        if ($this->option('import-cron')) {
            $raw = file_get_contents('/etc/cron.d/trademinator');
            if ($raw === false) {
                throw new RuntimeException('Cannot read the existing system cron.');
            }
            $resources = WorkerPolicy::import($raw, config('platform.worker_resources'));
            $this->line(json_encode($resources, JSON_THROW_ON_ERROR));
            if (! $this->option('preview')) {
                $registry->savePolicy($resources, $revision, $host, true);
                $this->info("Saved process limits for $host. Existing cron remains unchanged.");
            }

            return self::SUCCESS;
        }
        $preview = $this->option('preview');
        if (! $preview) {
            if (! config('platform.registered') || config('queue.default') !== 'redis') {
                throw new RuntimeException('Node registration and shared Redis queues are required.');
            }
            if (! $node->has('worker') && ! $node->has('scheduler')) {
                return self::SUCCESS;
            }
            if (! $release->cycle()) {
                return self::FAILURE;
            }
        }
        $resources = config('platform.worker_resources');
        $pools = config('platform.pools');
        $allowed = $node->queues();
        $scheduler = $node->has('scheduler');
        $worker = $node->has('worker');
        if ($preview && ! config('platform.registered')) {
            $template = DB::table('platform_nodes')->useWritePdo()->where('hostname', $host)->first();
            $first = ! $registry->snapshot()['nodes'];
            $roles = explode(',', $template->roles ?? ($first ? 'web,api,scheduler,worker' : 'worker'));
            $scheduler = in_array('scheduler', $roles, true);
            $worker = in_array('worker', $roles, true);
            $names = DB::table('worker_queue_roles')->useWritePdo()->where('hostname', $host)->value('queues');
            $allowed = $worker ? ($first ? WorkerPolicy::POOLS : json_decode($names ?? '[]', true, flags: JSON_THROW_ON_ERROR)) : [];
        }
        $jobs = [];
        $drained = $node->drained();
        // schedule:run also refreshes local CCXT metadata. routes/console.php
        // registers shared dispatches only when the node has the scheduler role.
        if ($worker || $scheduler) {
            $jobs['scheduler'] = ['nice' => 0, 'args' => ['schedule:run']];
        }
        foreach (WorkerPolicy::POOLS as $name) {
            $pool = $pools[$name];
            $local = $resources['queues'][$name];
            if (! in_array($name, $allowed, true) || $drained) {
                continue;
            }
            for ($i = 1; $i <= $local['count']; $i++) {
                $args = ['trademinator:queue-work', WorkerPolicy::connection($name), '--pool='.$name, '--slot='.$i,
                    '--memory='.$local['memory'], '--max-time='.$pool['lifetime'], '--timeout='.$pool['timeout'],
                    '--tries='.$pool['tries'], '--sleep='.$pool['sleep']];
                if ($pool['empty']) {
                    $args[] = '--stop-when-empty';
                }
                $jobs[$name.'-'.$i] = ['nice' => $local['nice'], 'args' => $args];
            }
        }
        if ($preview) {
            $this->line(json_encode(['host' => $host, 'registered' => config('platform.registered'), 'scheduler' => $scheduler,
                'revision' => $revision, 'php_mib' => $resources['php'], 'plan' => $jobs], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }
        if (! is_executable('/usr/bin/nice') || ! is_executable('/usr/bin/flock') || ! is_writable(storage_path('logs')) || ! is_writable(storage_path('framework'))) {
            throw new RuntimeException('Check nice, flock and local storage permissions.');
        }
        $redis = app('redis')->connection();
        $tick = 'm8:node-tick:'.$host.':'.intdiv(time(), 60);
        $claimed = $redis->eval(<<<'LUA'
local state = redis.call('get',KEYS[1])
if not state or tostring(cjson.decode(state).revision) ~= ARGV[1] then return -1 end
if not redis.call('set',KEYS[2],ARGV[1],'NX','EX',125) then return 0 end
return 1
LUA, 2, PlatformRegistry::KEY, $tick, (string) $revision);
        if ((int) $claimed === -1) {
            throw new RuntimeException('Settings changed. Waiting for the next cron cycle.');
        }
        if ((int) $claimed !== 1) {
            return self::SUCCESS;
        }
        $health = MachineResources::sample();
        if ($worker) {
            WorkerMetrics::capture($host, $health);
        }
        $probe = $worker && ! $drained && $health['available'] >= 512
            && app(WorkerCapacity::class)->pending($health);
        // Reserve up to four small probe children only on a due tick. If that
        // would displace the last eligible consumer, leave calibration pending.
        if ($probe) {
            $reserved = $health;
            $reserved['available'] -= 512;
            if (count($jobs) === 1 || MachineResources::budget($reserved, $resources['php'], 1)) {
                $health = $reserved;
            } else {
                $probe = false;
            }
        }
        $jobs = MachineResources::plan($jobs, $resources['php'], $health, intdiv(time(), 60));
        foreach ($jobs as $id => $job) {
            $this->launch($id, $job, $resources['php'], $revision);
        }
        if ($probe) {
            $this->launch('capacity', ['nice' => 10, 'args' => ['trademinator:capacity-sample']], min(128, $resources['php']), $revision);
        }

        return self::SUCCESS;
    }

    private function launch(string $id, array $job, int $memory, int $revision): void
    {
        // The launcher exits immediately. Local per-process locks let other
        // pools keep ticking during a long fit. Redis still owns each lease.
        $args = ['/usr/bin/flock', '-n', storage_path('framework/m8-'.$id.'.lock'), '/usr/bin/nice', '-n', (string) $job['nice'], PHP_BINARY];
        if (php_ini_loaded_file() !== false) {
            array_push($args, '-c', php_ini_loaded_file());
        }
        array_push($args, '-d', 'memory_limit='.$memory.'M', base_path('artisan'), ...$job['args']);
        // Only positional arguments enter the fixed shell program.
        $log = storage_path('logs/'.$id.'-cron.log');
        if (! is_writable(file_exists($log) ? $log : dirname($log))) {
            throw new RuntimeException("Cannot append to $log.");
        }
        (new Process(['/bin/sh', '-c', 'log=$1; shift; "$@" </dev/null >>"$log" 2>&1 &', 'node-run', $log, ...$args],
            base_path(), ['TRADEMINATOR_NODE_REVISION' => (string) $revision, 'TRADEMINATOR_LAUNCH_PROOF' => app(PlatformRelease::class)->launchProof()]))->mustRun();
    }
}
