<?php

namespace App\Domain\Operations;

use Illuminate\Events\CallQueuedListener;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobTimedOut;
use Throwable;

final class EffortRouter
{
    private const WRAPPERS = [
        'SendQueuedNotifications' => SendQueuedNotifications::class,
        'SendQueuedMailable' => SendQueuedMailable::class,
        'CallQueuedListener' => CallQueuedListener::class,
    ];

    // Reference CPU seconds, non-CPU seconds, stable hosts only.
    public const SEEDS = [
        'SendQueuedNotifications' => [.1, 10, true], 'SendQueuedMailable' => [.1, 10, true], 'CallQueuedListener' => [1, 15, true],
        'ScheduledMaintenance' => [120, 300, true],
        'NewsIntakeWork' => [4, 25, true], 'MeasureNewsWindow' => [1, 30, true], 'EvaluateNewsCandidate' => [24, 5, true],
        'AuditCommercialAccount' => [.1, 2, false], 'ProcessCommercialPayment' => [.1, 15, false],
        'ReconcileCommercialFinance' => [2, 90, true], 'RecordMarketSignal' => [.2, 1, false],
        'CollectMarketFeed' => [.5, 8, false], 'SyncMarketCandles' => [1, 12, false],
        'BackfillMarketHistory' => [4, 100, true], 'RecoverMarketHistory' => [4, 100, true],
        'RepairMissingCandles' => [1, 45, true], 'BuildMarketFeatures' => [6, 4, false],
        'AnalyzeMarketAutoLabels' => [10, 5, true], 'BuildOwnerDatasetSnapshot' => [25, 40, true],
        'TrainMarketIntelligence' => [125, 15, true], 'RebuildBackfilledIntelligence' => [80, 60, true],
        'TrainIntelligenceTournament' => [120, 30, true], 'EvaluateTournamentStep' => [24, 5, false],
        'PublishTournamentShadow' => [1, 5, false], 'RunFairShadow' => [5, 8, false],
        'RunTournamentShadow' => [8, 8, false], 'ExportPortableArchivePart' => [20, 90, true],
        'ImportPortableArchivePart' => [35, 90, true], 'VerifyPortableArchivePart' => [8, 30, true],
    ];

    private ?array $machine = null;

    private float $refreshAt = 0;

    private ?array $running = null;

    private array $profiles = [];

    private bool $deferred = false;

    private ?array $selected = null;

    public function __construct(private PlatformNode $node) {}

    public function capacity(): array
    {
        if (! $this->machine || microtime(true) >= $this->refreshAt) {
            $this->machine = app(WorkerCapacity::class)->current();
            $this->refreshAt = microtime(true) + 10;
        }
        $this->machine['grade'] = config('platform.grade') === 'auto' ? $this->machine['auto_grade'] : (int) config('platform.grade');

        return $this->machine;
    }

    private function localName(string $name): string
    {
        return $name.':node:'.$this->node->hostname().':'.($this->capacity()['signature'] ?? '');
    }

    private function profileKey(string $queue, string $name): string
    {
        return 'm8:effort:v2:'.$queue.':'.$name;
    }

    public function predict(string $queue, array $row, array $machine): array
    {
        $name = $row['name'];
        $known = isset(self::SEEDS[$name]) && $row['class'] === (self::WRAPPERS[$name] ?? 'App\\Jobs\\'.$name);
        [$cpu,$wait,$stable] = $known ? self::SEEDS[$name] : [6, 60, true];
        $profile = [];
        if ($known) {
            $work = WorkloadProfile::name($row);
            $key = $this->profileKey($queue, $work);
            $profile = $this->profiles[$key] ??= app('redis')->connection()->hgetall($key);
        }
        // Prefer the host's own CPU and wait distribution after five comparable jobs.
        $speed = $machine['speed'];
        if ($known && isset($machine['signature']) && ($profile['n'] ?? 0) >= 5) {
            $localKey = $this->profileKey($queue, $this->localName($work));
            $local = $this->profiles[$localKey] ??= app('redis')->connection()->hgetall($localKey);
            if (($local['n'] ?? 0) >= 5) {
                $local['floor'] = max($local['floor'] ?? 0, ($profile['floor'] ?? 0) / $speed);
                $profile = $local;
                $speed = 1.;
            }
        }
        $samples = (int) ($profile['n'] ?? 0);
        if (($row['options']['replayFromMs'] ?? null) !== null || ($row['options']['mode'] ?? '') === 'score'
            || ($samples < 3 && in_array($name, ['EvaluateTournamentStep', 'RunFairShadow', 'RunTournamentShadow', 'BuildMarketFeatures'], true))) {
            $stable = true;
        }
        if ($samples >= 3) {
            $cpu = (float) $profile['cpu'];
            $wait = (float) $profile['wait'];
        }
        $cpu = max($cpu, (float) ($profile['floor'] ?? 0));
        $memory = (float) ($profile['memory'] ?? 0);
        $contention = 1 + min(1, max(0, ($machine['load'] ?? 0) - .8, $machine['pressure'] ?? 0));
        $predictedCpu = $cpu * $contention / max(.001, $speed);
        $grade = match (true) {
            $predictedCpu > 60 || $memory > 320 => 5, $predictedCpu > 15 || $memory > 224 => 4,
            $predictedCpu > 2 || $memory > 128 => 3, $predictedCpu > .25 || $memory > 64 => 2,default => 1,
        };
        $seconds = (int) ceil(1.25 * max($predictedCpu + $wait, (float) ($profile['tail'] ?? 0)));

        return ['effort' => $grade, 'seconds' => $seconds, 'stable_only' => $stable, 'samples' => $samples, 'known' => $known,
            'timeouts' => (int) ($profile['timeouts'] ?? 0), 'memory' => $memory];
    }

    public function eligible(array $estimate, array $machine, bool $aged): bool
    {
        if (isset($machine['available']) && ($machine['memory'] ?? 0) > 0 && $estimate['memory'] > 0 && $machine['available'] < $estimate['memory'] * 1.2) {
            return false;
        }
        if ($machine['availability'] === 'intermittent' && ($estimate['stable_only'] || $estimate['seconds'] > $machine['limit'] || $estimate['effort'] > $machine['grade'])) {
            return false;
        }

        return $estimate['effort'] <= $machine['grade'] || $aged;
    }

    public function deferred(): bool
    {
        return $this->deferred;
    }

    public function select(string $queue, array $rows, bool $preferSmaller = true): ?array
    {
        $machine = $this->capacity();
        $this->deferred = false;
        $this->profiles = [];
        $this->selected = null;
        foreach ($rows as $row) {
            $estimate = $this->predict($queue, $row, $machine);
            $wait = now()->timestamp - ($row['created_at'] ?? 0);
            if (! $this->eligible($estimate, $machine, $row['aged'] || ! $estimate['known'] || $wait >= 60 || $queue === config('intelligence.signals.queue'))) {
                continue;
            }
            // Give a smaller active consumer first refusal without changing queue order.
            if ($preferSmaller && $machine['grade'] > $estimate['effort'] && $wait < 5 && ! $row['aged'] && ! $row['manual'] && $queue !== config('intelligence.signals.queue')) {
                for ($grade = $estimate['effort']; $grade < $machine['grade']; $grade++) {
                    if (app('redis')->connection()->exists("m8:ready:$queue:$grade")) {
                        $this->deferred = true;

                        return null;
                    }
                }
            }
            $this->selected = $estimate;

            return $row;
        }

        return null;
    }

    public function offer(string $queue): void
    {
        if (! $this->node->intermittent()) {
            app('redis')->connection()->setex('m8:ready:'.$queue.':'.$this->capacity()['grade'], 4, '1');
        }
    }

    public function selection(): array
    {
        return $this->selected ?? [];
    }

    private function cpu(): float
    {
        $total = 0;
        foreach ([0, 1] as $who) {
            $r = getrusage($who);
            foreach (['ru_utime', 'ru_stime'] as $key) {
                $total += $r[$key.'.tv_sec'] + $r[$key.'.tv_usec'] / 1e6;
            }
        }

        return $total;
    }

    public function begin(JobProcessing $event): void
    {
        if (! config('platform.distributed') || ! $this->selected || ! $this->selected['known']) {
            return;
        }
        $row = app(QueuePayload::class)->read($event->job->getRawBody());
        $queue = $event->job->getQueue();
        $enqueued = $event->job->payload()['queue_context']['enqueued_ms'] ?? ($row['created_at'] * 1000);
        if (is_numeric($enqueued) && $enqueued > 0) {
            app(PlatformMetrics::class)->record('wait.'.$queue, microtime(true) * 1000 - $enqueued);
        }
        $this->running = [$event->job, $queue, WorkloadProfile::name($row), hrtime(true), $this->cpu()];
        $this->selected = null;
    }

    public function finish(JobAttempted|JobTimedOut $event): void
    {
        if (! $this->running || $this->running[0] !== $event->job) {
            return;
        }
        [, $queue,$name,$start,$cpu] = $this->running;
        $this->running = null;
        $timeout = $event instanceof JobTimedOut;
        if (! $timeout && (! $event->successful() || $event->job->isReleased())) {
            return;
        }
        try {
            $this->observe($queue, $name, (hrtime(true) - $start) / 1e9, max(0, $this->cpu() - $cpu),
                $this->capacity()['speed'], $timeout, $event->memoryUsage ?? 0);
        } catch (Throwable) {
            // A failed observation must never retry an already completed job.
        }
    }

    public function observe(string $queue, string $name, float $wall, float $cpu, float $speed, bool $timeout, float $memory = 0): void
    {
        $this->recordSample($queue, $name, $wall, $cpu, $speed, $timeout, $memory);
        $this->recordSample($queue, $this->localName($name), $wall, $cpu, 1., $timeout, $memory);
    }

    private function recordSample(string $queue, string $name, float $wall, float $cpu, float $speed, bool $timeout, float $memory): void
    {
        $key = $this->profileKey($queue, $name);
        unset($this->profiles[$key]);
        app('redis')->connection()->eval(<<<'LUA'
local key=KEYS[1]
local function value(k) return tonumber(redis.call('hget',key,k) or '0') end
local wall,cpu,speed,memory=tonumber(ARGV[1]),tonumber(ARGV[2]),tonumber(ARGV[3]),tonumber(ARGV[5])
local floor=value('floor')
redis.call('hset',key,'tail',math.max(wall,value('tail')*.85))
if ARGV[4]=='1' then
    redis.call('hincrby',key,'timeouts',1)
    if cpu>=wall*.6 then redis.call('hset',key,'floor',math.max(floor,cpu*speed*1.5)) end
else
    local n=redis.call('hincrby',key,'n',1)
    local weight=1/math.min(n,5)
    local function sample(k,x) redis.call('hset',key,k,value(k)*(1-weight)+x*weight) end
    sample('cpu',cpu*speed)
    sample('wait',math.max(0,wall-cpu))
    sample('memory',memory)
    redis.call('hset',key,'floor',floor*.75)
end
redis.call('expire',key,2592000)
return 1
LUA, 1, $key, $wall, $cpu, $speed, $timeout ? 1 : 0, $memory);
    }
}
