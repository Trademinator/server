<?php

namespace App\Domain\Intelligence;

use App\Domain\Operations\ManagedRedisQueue;
use App\Domain\Operations\QueuePriority;
use App\Domain\Operations\WorkerRegistry;
use App\Domain\Operations\WorkloadProfile;
use App\Jobs\EvaluateTournamentStep;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Durable research-only work list. Queue messages are disposable wakeups;
 * a matching database lease is the only authority to execute or commit a step.
 */
final class DistributedTournament
{
    public const JOB_TIMEOUT = 180;

    public const RUNNING_LEASE = 240;

    public const QUEUED_LEASE = 3600;

    public const MAX_ATTEMPTS = 2;

    public const MAX_DISPATCHES = 5;

    public const MAX_IN_FLIGHT = 24;

    public const MAX_ACTIVE_RUNS = 8;

    private const ACTIVE_PHASES = ['validation', 'holdout'];

    private const TERMINAL = ['completed', 'failed', 'cancelled'];

    public function __construct(
        private TournamentComparison $comparisons,
        private TournamentRunStore $runs,
        private FairResearchTournament $fair,
        private FairIncumbentComparison $incumbent,
        private QueuePriority $priority,
    ) {}

    public function assertQueue(): void
    {
        $connection = (string) (config('intelligence.tournament.connection') ?: config('queue.default'));
        $driver = config('queue.connections.'.$connection.'.driver');
        if (! in_array($driver, ['redis', 'database'], true)
            || (int) config('queue.connections.'.$connection.'.retry_after') < 1200) {
            throw new RuntimeException('Distributed tournament requires persistent Redis/database queue with sufficient retry reservation.');
        }
        $cacheDriver = config('cache.stores.'.config('cache.default').'.driver');
        if (! app()->environment('testing') && ! in_array($cacheDriver, ['redis', 'database'], true)) {
            throw new RuntimeException('Distributed tournament requires a shared Redis/database cache for coordination.');
        }
        $queue = Queue::connection($connection);
        if ($queue instanceof ManagedRedisQueue && $queue->getConnection()->exists(app(WorkerRegistry::class)->maintenanceKey())) {
            throw new RuntimeException('Queue maintenance is active.');
        }
    }

    public function start(string $hash): string
    {
        return $this->startFrozen($hash);
    }

    /** @return array{market: string, reason?: string, run_id?: string, assumptions?: list<string>} */
    public function requestEligible(string $datasetId, int $maxRows, bool $preview, ?object $cycle = null): array
    {
        $request = $this->comparisons->forEligibleDispatch($datasetId, $maxRows, $preview);
        if ($preview || isset($request['reason'])) {
            return $request;
        }

        return [
            'market' => $request['market'],
            'run_id' => $this->startFrozen($request['hash'], $request['balance'], $cycle),
            'assumptions' => $request['balance']['rules']['assumptions'] ?? [],
        ];
    }

    private function startFrozen(string $hash, ?array $balance = null, ?object $cycle = null): string
    {
        $this->assertQueue();
        $cohort = $this->comparisons->load($hash);
        $market = TournamentComparison::marketKey($cohort);
        $lock = Cache::lock('trademinator:fair-tournament:'.$market, 60);
        if (! $lock->get()) {
            throw new RuntimeException('A fair tournament is already being prepared or evaluated for this market.');
        }

        try {
            $balance ??= app(TournamentBalanceComparison::class)->freeze($cohort);
            $startLock = Cache::lock('trademinator:distributed-tournament:start', 60);
            if (! $startLock->get()) {
                throw new RuntimeException('Another distributed tournament is being prepared.');
            }
            try {
                return DB::transaction(function () use ($hash, $cohort, $market, $balance, $cycle): string {
                    $existing = DB::table('tournament_distributed_runs as d')
                        ->join('intelligence_tournament_runs as r', 'r.run_id', '=', 'd.run_id')
                        ->where('d.active_market_key', $market)->first(['r.run_id', 'r.cohort_sha256']);
                    if ($existing !== null) {
                        if ($cycle !== null) {
                            throw new RuntimeException('Another run is already active.');
                        }
                        if ($existing->cohort_sha256 === $hash) {
                            return $existing->run_id;
                        }
                        throw new RuntimeException('Another distributed cohort is active for this market.');
                    }
                    if (DB::table('tournament_distributed_runs')->whereNotNull('active_market_key')->count() >= self::MAX_ACTIVE_RUNS) {
                        throw new RuntimeException('Distributed tournament active-run limit reached.');
                    }
                    $manifest = $this->fair->manifest($hash, $cohort, null, 'distributed', $balance);
                    $manifest['distributed_policy'] = [
                        'version' => TournamentBalanceComparison::DISTRIBUTED, 'job_timeout_seconds' => self::JOB_TIMEOUT,
                        'running_lease_seconds' => self::RUNNING_LEASE, 'queued_lease_seconds' => self::QUEUED_LEASE,
                        'maximum_attempts_per_step' => self::MAX_ATTEMPTS, 'maximum_dispatches_per_step' => self::MAX_DISPATCHES,
                        'retained_fit_version' => EvaluatedResearchFit::VERSION,
                    ];
                    $id = $this->runs->begin($hash, $cohort, $manifest);
                    $marketId = DB::table('markets as m')->join('exchanges as e', 'e.exchange_id', '=', 'm.exchange_id')
                        ->where('e.class', $cohort['exchange'])->where('m.symbol', $cohort['symbol'])->value('m.market_id');
                    DB::table('tournament_distributed_runs')->insert([
                        'run_id' => $id, 'active_market_key' => $market, 'market_id' => $marketId,
                        'phase' => 'validation', 'requested_at' => now()->timestamp, 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $steps = [];
                    foreach (TournamentComparison::TARGETS as $target => $classes) {
                        foreach ($manifest['candidates'][$target] as $algorithm => $variants) {
                            foreach ($variants as $variant => $plan) {
                                foreach ($cohort['targets'][$target]['folds'] as $split) {
                                    $hint = WorkloadProfile::tournament($algorithm, $target, $variant, $split, $cohort, $plan);
                                    $steps[] = $this->step($id, 'fold', $target, $algorithm, $variant, $split['split_sha256'], hint: $hint);
                                }
                            }
                        }
                    }
                    $steps[] = $this->step($id, 'select', status: 'blocked');
                    foreach (array_chunk($steps, 40) as $batch) {
                        DB::table('tournament_evaluation_steps')->insert($batch);
                    }
                    $this->advance($id, 'validation');
                    if ($cycle !== null) {
                        if ($cycle->market_key !== $market || $cycle->incumbent_id !== ($manifest['incumbent']['model_id'] ?? null)) {
                            throw new RuntimeException('Weekly incumbent changed while freezing the cohort.');
                        }
                        WeeklyTournament::advance($cycle, 'evaluating', 'distributed_tournament_started',
                            ['cohort' => $hash], ['run_id' => $id, 'dataset_id' => $cohort['dataset_id']]);
                    }

                    return $id;
                }, 3);
            } finally {
                $startLock->release();
            }
        } finally {
            $lock->release();
        }
    }

    private static function key(string $kind, ?string $target = null, ?string $algorithm = null, ?string $variant = null, ?string $split = null): string
    {
        return ComparisonDigest::hash([$kind, $target, $algorithm, $variant, $split]);
    }

    private function step(string $run, string $kind, ?string $target = null, ?string $algorithm = null,
        ?string $variant = null, ?string $split = null, string $status = 'pending', ?string $hint = null): array
    {
        return [
            'effort_hint' => $hint ?? $kind, 'step_id' => (string) Str::uuid7(), 'run_id' => $run, 'step_key' => self::key($kind, $target, $algorithm, $variant, $split),
            'kind' => $kind, 'target' => $target, 'algorithm' => $algorithm, 'variant_id' => $variant, 'split_sha256' => $split,
            'status' => $status, 'available_at' => now()->timestamp, 'created_at' => now(), 'updated_at' => now(),
        ];
    }

    /** The scheduler reads small metadata only; no cohort hydration or model fitting. */
    public function dispatch(int $limit = 12): array
    {
        $this->assertQueue();
        if ($limit < 1 || $limit > self::MAX_IN_FLIGHT) {
            throw new InvalidArgumentException('Dispatch limit must be between 1 and '.self::MAX_IN_FLIGHT.'.');
        }
        $lock = Cache::lock('trademinator:distributed-tournament:dispatch', 60);
        if (! $lock->get()) {
            return ['queued' => 0, 'recovered' => 0, 'errors' => 0];
        }
        try {
            $recovered = $this->recover();
            $available = min($limit, self::MAX_IN_FLIGHT - DB::table('tournament_evaluation_steps')->whereIn('status', ['queued', 'running'])->count());
            if ($available <= 0) {
                return ['queued' => 0, 'recovered' => $recovered, 'errors' => 0];
            }
            $queue = (string) config('intelligence.tournament.queue', 'tournament');
            $ageCutoff = now()->timestamp - $this->priority->agingSeconds($queue);
            $query = DB::table('tournament_evaluation_steps as s')
                ->join('tournament_distributed_runs as d', 'd.run_id', '=', 's.run_id')
                ->join('intelligence_tournament_runs as r', 'r.run_id', '=', 's.run_id')
                ->leftJoinSub($this->priority->subscriberCountsQuery(), 'subscribers', 'subscribers.market_id', '=', 'd.market_id')
                ->whereIn('d.phase', self::ACTIVE_PHASES)->where('r.status', 'running')
                ->where('s.status', 'pending')->where('s.available_at', '<=', now()->timestamp);
            if (config('queue_management.priority_enabled', true)) {
                $query->orderByRaw('CASE WHEN d.requested_at <= ? THEN 0 ELSE 1 END', [$ageCutoff])
                    ->orderByRaw('CASE WHEN d.requested_at <= ? THEN d.requested_at ELSE -COALESCE(subscribers.subscriber_count,0) END', [$ageCutoff]);
            }
            $steps = $query->orderBy('d.requested_at')->orderBy('s.step_id')->limit($available)
                ->get(['s.step_id', 's.run_id', 'r.dataset_id', 'd.requested_at', 's.effort_hint']);
            $queued = $errors = 0;
            foreach ($steps as $step) {
                if (! $lock->isOwnedByCurrentProcess()) {
                    break;
                }
                $token = $this->reserve($step->run_id, $step->step_id);
                if ($token === null) {
                    continue;
                }
                try {
                    Bus::dispatch(new EvaluateTournamentStep($step->run_id, $step->step_id, $step->dataset_id, $token, (int) $step->requested_at, $step->effort_hint));
                    $queued++;
                } catch (Throwable $error) {
                    // A push may have succeeded before a transport exception.
                    // Revoke only this token; any delivered copy is harmless.
                    $this->retry($step->run_id, $step->step_id, $token, 'dispatch_failed: '.$error::class);
                    $errors++;
                }
            }

            return compact('queued', 'recovered', 'errors');
        } finally {
            $lock->release();
        }
    }

    private function control(string $run): ?object
    {
        return DB::table('tournament_distributed_runs')->where('run_id', $run)->lockForUpdate()->first();
    }

    private function active(?object $control): bool
    {
        return $control !== null && in_array($control->phase, self::ACTIVE_PHASES, true);
    }

    private function reserve(string $run, string $id): ?string
    {
        return DB::transaction(function () use ($run, $id): ?string {
            if (! $this->active($this->control($run))) {
                return null;
            }
            $step = DB::table('tournament_evaluation_steps')->where('run_id', $run)->where('step_id', $id)->lockForUpdate()->first();
            if ($step === null || $step->status !== 'pending' || $step->available_at > now()->timestamp) {
                return null;
            }
            $token = (string) Str::uuid7();
            $this->update($id, [
                'status' => 'queued', 'lease_token' => $token, 'lease_until' => now()->timestamp + self::QUEUED_LEASE,
                'dispatches' => $step->dispatches + 1,
            ]);

            return $token;
        }, 3);
    }

    /** Claim exactly one current queue token; stale duplicates perform no work. */
    public function claim(string $run, string $id, string $token): ?object
    {
        return DB::transaction(function () use ($run, $id, $token): ?object {
            if (! $this->active($this->control($run))) {
                return null;
            }
            $step = DB::table('tournament_evaluation_steps')->where('run_id', $run)->where('step_id', $id)->lockForUpdate()->first();
            if ($step === null || $step->status !== 'queued' || $step->lease_token !== $token || $step->lease_until <= now()->timestamp) {
                return null;
            }
            $changes = [
                'status' => 'running', 'attempts' => $step->attempts + 1, 'lease_until' => now()->timestamp + self::RUNNING_LEASE,
                'started_at_ms' => now()->getTimestampMs(), 'worker_host' => substr((string) gethostname(), 0, 255),
            ];
            $this->update($id, $changes);

            return (object) [...(array) $step, ...$changes];
        }, 3);
    }

    /** An executing worker evaluates only one persisted step. */
    public function work(string $run, string $id, string $token): void
    {
        $step = $this->claim($run, $id, $token);
        if ($step === null) {
            return;
        }
        $started = hrtime(true);
        try {
            $this->guard();
            [$cohort, $manifest] = $this->inputs($run);
            $target = $step->target;
            $deadline = hrtime(true) + FairResearchTournament::CANDIDATE_SECONDS * 1_000_000_000;
            if (in_array($step->kind, ['fold', 'holdout'], true)) {
                if (ComparisonDigest::hash(FairCandidateEvaluator::runtime()) !== ComparisonDigest::hash($manifest['runtime'])) {
                    throw new RuntimeException('worker_runtime_mismatch');
                }
                $split = $step->kind === 'holdout' ? $cohort['targets'][$target]['holdout']
                    : collect($cohort['targets'][$target]['folds'])->firstWhere('split_sha256', $step->split_sha256);
                if (! is_array($split) || $split['split_sha256'] !== $step->split_sha256) {
                    throw new RuntimeException('Frozen split does not match scheduled step.');
                }
                $plan = $manifest['candidates'][$target][$step->algorithm][$step->variant_id];
                $result = $this->fair->evaluateSplit($cohort['rows'], $target, $step->algorithm, $step->variant_id, $plan, $split,
                    $manifest['thresholds'][$target], $manifest['runtime'], $deadline, true, $step->kind === 'holdout',
                    $step->kind === 'holdout' && ($manifest['distributed_policy']['retained_fit_version'] ?? null) === EvaluatedResearchFit::VERSION);
                if (in_array($result['reason'] ?? '', ['candidate_timeout', 'candidate_subprocess_failed', 'temporary_file_unavailable', 'incomplete_candidate_input', 'evaluation_budget_exhausted'], true)
                    || str_starts_with($result['reason'] ?? '', 'candidate_error:')) {
                    throw new RuntimeException($result['reason']);
                }
            } elseif ($step->kind === 'incumbent') {
                if (ComparisonDigest::hash(FairCandidateEvaluator::runtime()) !== ComparisonDigest::hash($manifest['runtime'])) {
                    throw new RuntimeException('worker_runtime_mismatch');
                }
                $pin = $target === 'outcome' ? ($manifest['outcome_incumbent'] ?? $manifest['incumbent']) : $manifest['incumbent'];
                $result = $this->incumbent->evaluate($pin, $cohort, $target,
                    $manifest['thresholds'][$target]['minimum_prediction_probability'], $deadline);
            } elseif ($step->kind === 'select') {
                $result = [];
                foreach (TournamentComparison::TARGETS as $name => $classes) {
                    $result[$name] = $this->fair->selectTarget($cohort, $name, $classes, $manifest['candidates'][$name], $manifest['thresholds'][$name],
                        fn (string $algorithm, string $variant, array $plan, array $split): array => $this->result($run, self::key('fold', $name, $algorithm, $variant, $split['split_sha256'])));
                }
            } elseif ($step->kind === 'finalize') {
                $selection = $this->result($run, self::key('select'));
                $tasks = [];
                foreach (TournamentComparison::TARGETS as $name => $classes) {
                    $splitHash = $cohort['targets'][$name]['holdout']['split_sha256'];
                    $tasks[$name] = $this->fair->finishTarget($cohort, $name, $selection[$name], $manifest['thresholds'][$name],
                        fn (string $algorithm, string $variant): array => $this->result($run, self::key('holdout', $name, $algorithm, $variant, $splitHash)),
                        fn (): array => $this->result($run, self::key('incumbent', $name, split: $splitHash)));
                }
                $result = $this->fair->report($run, $cohort, $manifest, $tasks);
            } else {
                throw new RuntimeException('Unknown distributed tournament step.');
            }
            $this->guard();
            $this->finish($step, $token, $cohort, $manifest, $result, (int) round((hrtime(true) - $started) / 1e6));
        } catch (Throwable $error) {
            $this->retry($run, $id, $token, substr($error->getMessage(), 0, 1000), elapsedMs: (int) round((hrtime(true) - $started) / 1e6));
        }
    }

    private function guard(): void
    {
        if (app()->bound(WorkerRegistry::class)) {
            app(WorkerRegistry::class)->guard(force: true);
        }
    }

    private function inputs(string $run): array
    {
        $record = DB::table('intelligence_tournament_runs')->where('run_id', $run)->first(['status', 'cohort_sha256', 'manifest', 'manifest_sha256']);
        if ($record === null || $record->status !== 'running' || ! hash_equals($record->manifest_sha256, hash('sha256', $record->manifest))) {
            throw new RuntimeException('Distributed run missing, inactive or manifest checksum mismatch.');
        }
        $manifest = json_decode($record->manifest, true, flags: JSON_THROW_ON_ERROR);
        if (($manifest['execution_mode'] ?? null) !== 'distributed' || ($manifest['evaluator_version'] ?? null) !== FairResearchTournament::VERSION
            || ($manifest['metrics_version'] ?? null) !== FairTournamentMetrics::VERSION || ($manifest['cohort_sha256'] ?? null) !== $record->cohort_sha256
            || ($manifest['candidate_seconds'] ?? null) !== FairResearchTournament::CANDIDATE_SECONDS
            || ! in_array($manifest['distributed_policy']['version'] ?? null, ['durable-steps-v1', 'durable-steps-relative-v2', TournamentBalanceComparison::DISTRIBUTED], true)
            || ($manifest['distributed_policy']['job_timeout_seconds'] ?? null) !== self::JOB_TIMEOUT
            || ($manifest['distributed_policy']['running_lease_seconds'] ?? null) !== self::RUNNING_LEASE) {
            throw new RuntimeException('Distributed run evaluator is incompatible.');
        }

        $cohort = $this->comparisons->load($record->cohort_sha256);
        if (DailyTournamentWindows::applies($cohort) && (($manifest['comparison_version'] ?? null) !== DailyTournamentWindows::VERSION
            || ($manifest['selection_policy'] ?? null) !== DailyTournamentWindows::SELECTION)) {
            throw new RuntimeException('Daily comparison and selection policies differ.');
        }
        foreach (TournamentComparison::TARGETS as $target => $_) {
            $relative = FairTournamentRanking::usesRelativeQuality($manifest['thresholds'][$target] ?? []);
            $balance = $manifest['distributed_policy']['version'] === TournamentBalanceComparison::DISTRIBUTED;
            $selection = $balance ? TournamentBalanceComparison::selection($cohort) : RelativePrimaryQuality::SELECTION_POLICY;
            if ($relative !== ($manifest['distributed_policy']['version'] !== 'durable-steps-v1')
                || ($relative && ($manifest['selection_policy'] ?? null) !== $selection)
                || ($target === 'action' && ($manifest['thresholds']['action']['profit_window'] ?? null)
                    !== (DailyTournamentWindows::applies($cohort) ? DailyTournamentWindows::SELECTION : null))
                || (($target === 'action' && $balance) !== isset($manifest['thresholds'][$target]['balance']))
                || ($target === 'action' && $balance && ! in_array($manifest['thresholds'][$target]['balance']['version'] ?? null,
                    [TournamentBalanceComparison::LEGACY_VERSION, TournamentBalanceComparison::PREVIOUS_VERSION, TournamentBalanceComparison::VERSION], true))) {
                throw new RuntimeException('Distributed run ranking policy is incompatible.');
            }
            if ($target === 'action' && $balance) {
                TournamentProfit::assertPolicy($manifest['thresholds'][$target]['balance']);
            }
        }

        return [$cohort, $manifest];
    }

    private function result(string $run, string $key): array
    {
        $step = DB::table('tournament_evaluation_steps')->where('run_id', $run)->where('step_key', $key)->first(['status', 'result', 'result_sha256']);
        if ($step === null || ! in_array($step->status, ['completed', 'failed'], true) || ! is_string($step->result)
            || ! is_string($step->result_sha256) || ! hash_equals($step->result_sha256, hash('sha256', $step->result))) {
            throw new RuntimeException('Required tournament step result missing or checksum mismatch.');
        }

        return json_decode($step->result, true, flags: JSON_THROW_ON_ERROR);
    }

    private function finish(object $step, string $token, array $cohort, array $manifest, array $result, int $elapsedMs): void
    {
        DB::transaction(function () use ($step, $token, $cohort, $manifest, $result, $elapsedMs): void {
            $control = $this->control($step->run_id);
            if (! $this->active($control)) {
                return;
            }
            $current = DB::table('tournament_evaluation_steps')->where('step_id', $step->step_id)->lockForUpdate()->first();
            if ($current === null || $current->status !== 'running' || $current->lease_token !== $token || $current->lease_until <= now()->timestamp) {
                return;
            }
            $this->guard();
            if ($step->kind === 'select') {
                $work = [];
                foreach (TournamentComparison::TARGETS as $target => $classes) {
                    $split = $cohort['targets'][$target]['holdout']['split_sha256'];
                    foreach ($result[$target]['candidates'] as $algorithm => $candidate) {
                        if ($candidate['validation']['complete']) {
                            $variant = $candidate['selected_variant'];
                            $hint = WorkloadProfile::tournament($algorithm, $target, $variant,
                                $cohort['targets'][$target]['holdout'], $cohort, $manifest['candidates'][$target][$algorithm][$variant]);
                            $work[] = $this->step($step->run_id, 'holdout', $target, $algorithm, $variant, $split, hint: $hint);
                        }
                    }
                    $work[] = $this->step($step->run_id, 'incumbent', $target, split: $split);
                }
                $work[] = $this->step($step->run_id, 'finalize', status: 'blocked');
                DB::table('tournament_evaluation_steps')->insert($work);
                DB::table('tournament_distributed_runs')->where('run_id', $step->run_id)->update(['phase' => 'holdout', 'updated_at' => now()]);
                $control->phase = 'holdout';
            } elseif ($step->kind === 'finalize') {
                $this->runs->complete($step->run_id, $cohort, $result, publishLatest: false);
                $result = ['run_id' => $step->run_id, 'report_sha256' => ComparisonDigest::hash($result)];
                DB::table('tournament_distributed_runs')->where('run_id', $step->run_id)->update([
                    'phase' => 'completed', 'active_market_key' => null, 'updated_at' => now(),
                ]);
            }
            $result = app(EvaluatedResearchFit::class)->persist($step, $result, $cohort);
            $bytes = ComparisonDigest::encode($result);
            $this->update($step->step_id, [
                'status' => 'completed', 'lease_token' => null, 'lease_until' => null,
                'elapsed_ms' => $elapsedMs, 'peak_memory_mib' => (int) ceil(memory_get_peak_usage(true) / 1048576),
                'result' => $bytes, 'result_sha256' => hash('sha256', $bytes),
                'result_status' => $result['status'] ?? 'completed', 'result_reason' => isset($result['reason']) ? substr($result['reason'], 0, 1000) : null,
                'attempt_history' => $this->history($current, 'completed', $result['reason'] ?? null, $elapsedMs),
            ]);
            $this->advance($step->run_id, $control->phase);
        }, 3);
    }

    /** Recover failed dispatch/worker/lease; only the current token can change it. */
    public function retry(string $run, string $id, string $token, string $reason, bool $expiredOnly = false, ?int $elapsedMs = null): bool
    {
        return DB::transaction(function () use ($run, $id, $token, $reason, $expiredOnly, $elapsedMs): bool {
            $control = $this->control($run);
            if (! $this->active($control)) {
                return false;
            }
            $step = DB::table('tournament_evaluation_steps')->where('run_id', $run)->where('step_id', $id)->lockForUpdate()->first();
            if ($step === null || ! in_array($step->status, ['queued', 'running'], true) || $step->lease_token !== $token
                || ($expiredOnly && $step->lease_until > now()->timestamp)) {
                return false;
            }
            $terminal = $step->attempts >= self::MAX_ATTEMPTS || $step->dispatches >= self::MAX_DISPATCHES;
            $changes = [
                'status' => $terminal ? 'failed' : 'pending', 'lease_token' => null, 'lease_until' => null,
                'available_at' => now()->timestamp + 60, 'last_error' => substr($reason, 0, 1000),
                'attempt_history' => $this->history($step, $terminal ? 'failed' : 'retry', $reason, $elapsedMs),
            ];
            if ($terminal) {
                $result = ['status' => 'unavailable', 'reason' => 'step_retry_exhausted: '.substr($reason, 0, 800), 'score' => null,
                    'target' => $step->target, 'algorithm' => $step->algorithm, 'variant_id' => $step->variant_id, 'split_sha256' => $step->split_sha256];
                $bytes = ComparisonDigest::encode($result);
                $changes += ['result' => $bytes, 'result_sha256' => hash('sha256', $bytes),
                    'result_status' => 'unavailable', 'result_reason' => $result['reason'], 'elapsed_ms' => $elapsedMs];
            }
            $this->update($id, $changes);
            if ($terminal && in_array($step->kind, ['select', 'finalize'], true)) {
                $this->stop($run, 'failed', 'Coordinator step failed: '.$reason);
            } else {
                $this->advance($run, $control->phase);
            }

            return true;
        }, 3);
    }

    public function recover(): int
    {
        $count = 0;
        $expired = DB::table('tournament_evaluation_steps')->whereIn('status', ['queued', 'running'])
            ->where('lease_until', '<=', now()->timestamp)->orderBy('lease_until')->limit(100)
            ->get(['run_id', 'step_id', 'lease_token', 'status']);
        foreach ($expired as $step) {
            $count += (int) $this->retry($step->run_id, $step->step_id, $step->lease_token, $step->status.'_lease_expired', expiredOnly: true);
        }

        return $count;
    }

    /** Called with the run row locked, after a terminal step transition. */
    private function advance(string $run, string $phase): void
    {
        $kinds = match ($phase) {
            'validation' => ['fold'],
            'holdout' => ['holdout', 'incumbent'],
            default => [],
        };
        if ($kinds === [] || DB::table('tournament_evaluation_steps')->where('run_id', $run)
            ->whereIn('kind', $kinds)->whereNotIn('status', self::TERMINAL)->exists()) {
            return;
        }
        DB::table('tournament_evaluation_steps')->where('run_id', $run)->where('kind', $phase === 'validation' ? 'select' : 'finalize')
            ->where('status', 'blocked')->update(['status' => 'pending', 'available_at' => now()->timestamp, 'updated_at' => now()]);
    }

    private function history(object $step, string $state, ?string $reason, ?int $elapsed = null): string
    {
        $log = json_decode($step->attempt_history ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $log[] = [
            'dispatch' => $step->dispatches, 'attempt' => $step->attempts, 'state' => $state, 'prior_state' => $step->status,
            'worker_host' => $step->status === 'running' ? $step->worker_host : null,
            'started_at_ms' => $step->status === 'running' ? $step->started_at_ms : null,
            'finished_at_ms' => now()->getTimestampMs(), 'elapsed_ms' => $elapsed, 'reason' => $reason,
        ];

        return ComparisonDigest::encode($log);
    }

    private function update(string $id, array $changes): void
    {
        DB::table('tournament_evaluation_steps')->where('step_id', $id)->update([...$changes, 'updated_at' => now()]);
    }

    /** Operator cancellation stops the whole run, not just one required fold. */
    public function cancel(string $run, ?string $stepId = null, ?string $token = null): bool
    {
        return DB::transaction(function () use ($run, $stepId, $token): bool {
            if (! $this->active($this->control($run))) {
                return false;
            }
            if ($stepId !== null && ! DB::table('tournament_evaluation_steps')->where('run_id', $run)->where('step_id', $stepId)
                ->where('status', 'queued')->where('lease_token', $token)->exists()) {
                return false;
            }
            $this->stop($run, 'cancelled', 'Cancelled by operator.');

            return true;
        }, 3);
    }

    private function stop(string $run, string $status, string $reason): void
    {
        DB::table('tournament_evaluation_steps')->where('run_id', $run)->whereNotIn('status', self::TERMINAL)
            ->update(['status' => 'cancelled', 'lease_token' => null, 'lease_until' => null, 'updated_at' => now()]);
        DB::table('tournament_distributed_runs')->where('run_id', $run)->update([
            'phase' => $status, 'active_market_key' => null, 'updated_at' => now(),
        ]);
        DB::table('intelligence_tournament_runs')->where('run_id', $run)->where('status', 'running')->update([
            'status' => $status, 'failure' => substr($reason, 0, 1000), 'finished_at' => now(),
        ]);
    }

    public function progress(string $run, bool $includeSteps = false, int $page = 1): ?array
    {
        $control = DB::table('tournament_distributed_runs')->where('run_id', $run)->first(['phase', 'requested_at']);
        if ($control === null) {
            return null;
        }
        $query = DB::table('tournament_evaluation_steps')->where('run_id', $run);
        $counts = (clone $query)->groupBy('kind', 'status', 'result_status')
            ->select('kind', 'status', 'result_status')->selectRaw('COUNT(*) as steps, SUM(attempts) as attempts, SUM(elapsed_ms) as measured_elapsed_ms')->get();
        $result = ['phase' => $control->phase, 'requested_at' => (int) $control->requested_at, 'steps' => $counts->map(fn ($row): array => (array) $row)->all()];
        if ($includeSteps) {
            $result['step_page'] = max(1, $page);
            $result['step_page_size'] = 100;
            $result['total_steps'] = (clone $query)->count();
            $result['step_details'] = $query->orderBy('step_id')->forPage($result['step_page'], 100)
                ->get(['step_id', 'kind', 'target', 'algorithm', 'variant_id', 'split_sha256', 'status', 'result_status',
                    'result_reason', 'attempts', 'dispatches', 'available_at', 'lease_until', 'worker_host', 'started_at_ms',
                    'elapsed_ms', 'peak_memory_mib', 'last_error', 'attempt_history', 'result_sha256'])
                ->map(function ($row): array {
                    $data = (array) $row;
                    $data['attempt_history'] = json_decode($row->attempt_history ?? '[]', true, flags: JSON_THROW_ON_ERROR);

                    return $data;
                })->all();
        }

        return $result;
    }
}
