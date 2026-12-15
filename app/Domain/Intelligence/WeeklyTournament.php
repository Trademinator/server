<?php

namespace App\Domain\Intelligence;

use App\Domain\Features\FeatureEngine;
use App\Domain\Research\DatasetSnapshotBuilder;
use App\Domain\Research\DatasetStore;
use App\Domain\Research\SemanticLabels;
use App\Models\MarketFeature;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** One market/period cycle per Toronto Saturday. A durable record owns each asynchronous handoff. */
final class WeeklyTournament
{
    public const ZONE = 'America/Toronto';

    public const POLICY = 'saturday-action-v1';

    public const OPEN = ['pending', 'evaluating', 'observing', 'qualified'];

    public function __construct(
        private TournamentDispatchCandidates $candidates,
        private DistributedTournament $distributed,
        private ShadowComparisonRequirement $requirement,
        private FairShadowSession $shadows,
        private ModelStore $models,
        private DatasetStore $datasets,
        private DatasetSnapshotBuilder $builder,
        private OwnerTournamentReport $reports,
    ) {}

    public static function switchWindow(): bool
    {
        $date = now(self::ZONE);

        return $date->isSaturday() && $date->hour >= 6;
    }

    public static function intakeWindow(): bool
    {
        return self::switchWindow() && now(self::ZONE)->hour >= 8;
    }

    public static function evidence(object $cycle, array $data): string
    {
        return ComparisonDigest::encode([
            'policy' => self::POLICY, 'target' => 'action', 'market' => $cycle->market_key,
            'week' => $cycle->week_start, 'cycle' => $cycle->cycle_id, 'baseline' => $cycle->incumbent_id,
            'run' => $cycle->run_id, 'session' => $cycle->session_id, 'dataset' => $cycle->dataset_id,
            'model' => $cycle->activated_id, 'detail' => $data,
        ]);
    }

    /** Append a decision and advance the work pointer atomically, including inside run/session creation. */
    public static function advance(object $cycle, string $state, string $reason, array $data = [], array $fields = []): void
    {
        DB::transaction(function () use ($cycle, $state, $reason, $data, $fields): void {
            $updated = DB::table('weekly_tournament_cycles')->where('cycle_id', $cycle->cycle_id)
                ->where('state', $cycle->state)->where('attempts', $cycle->attempts)
                ->update([...$fields, 'state' => $state, 'reason' => Str::limit($reason, 155),
                    'attempts' => $state === $cycle->state ? $cycle->attempts + 1 : 0, 'updated_at' => now()]);
            if ($updated !== 1) {
                throw new RuntimeException('Concurrent weekly decision. Reload the durable cycle.');
            }
            self::record((object) [...(array) $cycle, ...$fields], $state, $reason, $data);
        });
    }

    private static function record(object $cycle, string $state, string $reason, array $data): void
    {
        $bytes = self::evidence($cycle, $data);
        DB::table('weekly_tournament_events')->insert([
            'event_id' => (string) Str::uuid7(), 'cycle_id' => $cycle->cycle_id, 'state' => $state,
            'reason' => Str::limit($reason, 155), 'evidence' => $bytes, 'sha256' => hash('sha256', $bytes), 'created_at' => now(),
        ]);
    }

    /** Follow the approved policy through routine refreshes. Health alerts never change production. */
    public function monitor(int $limit): void
    {
        $cycles = DB::table('weekly_tournament_cycles')->where('state', 'activated')
            ->where('health', '!=', 'superseded')->where('checked_at', '<=', now()->subHour())
            ->orderBy('checked_at')->limit($limit)->get();
        foreach ($cycles as $cycle) {
            $id = DB::table('intelligence_heads')->where('market_key', $cycle->market_key)->value('model_id');
            $health = 'head_missing';
            if ($id !== null) {
                try {
                    $head = $this->models->report($id);
                    $session = $head['action']['algorithmic']['provenance']['contract']['session'] ?? null;
                    if ($session !== $cycle->session_id) {
                        $health = $session !== null && DB::table('weekly_tournament_cycles')
                            ->where('market_key', $cycle->market_key)->where('session_id', $session)->where('state', 'activated')->exists()
                                ? 'superseded' : 'unexpected_policy_change';
                    } elseif (! ModelStore::isReadyReport($head)) {
                        $health = 'model_unavailable';
                    } else {
                        $this->models->verify($id);
                        $health = 'verified';
                    }
                } catch (Throwable $error) {
                    report($error);
                    $health = 'artifact_check_failed';
                }
            }
            DB::transaction(function () use ($cycle, $id, $health): void {
                $changed = DB::table('weekly_tournament_cycles')->where('cycle_id', $cycle->cycle_id)
                    ->where('checked_at', $cycle->checked_at)->update(['health' => $health, 'checked_at' => now()]);
                if ($changed && $health !== $cycle->health) {
                    self::record($cycle, 'monitoring', $health, ['current_model' => $id]);
                    if (! in_array($health, ['verified', 'superseded'], true)) {
                        logger()->warning('Weekly Action health check failed', ['cycle' => $cycle->cycle_id, 'reason' => $health]);
                    }
                }
            });
        }
    }

    /** @return array{scheduled:int,processed:int,errors:int} */
    public function tick(int $limit): array
    {
        $counts = ['scheduled' => 0, 'processed' => 0, 'errors' => 0];
        if (! config('intelligence.enabled')) {
            return $counts;
        }
        $this->distributed->assertQueue();
        $lock = Cache::lock('trademinator:weekly-action', 900);
        if (! $lock->get()) {
            return $counts;
        }
        try {
            $this->shadows->closeExpired();
            $until = microtime(true) + 200;
            $this->monitor($limit);
            $pending = DB::table('weekly_tournament_cycles as w')
                ->leftJoin('intelligence_tournament_runs as r', 'w.run_id', '=', 'r.run_id')
                ->leftJoin('fair_shadow_sessions as s', 'w.session_id', '=', 's.session_id')
                ->whereIn('w.state', self::OPEN)
                ->where(fn ($q) => $q->where('w.state', '!=', 'evaluating')->orWhereNull('r.status')->orWhere('r.status', '!=', 'running'))
                ->where(fn ($q) => $q->where('w.state', '!=', 'observing')->orWhereNull('s.status')->orWhereNotIn('s.status', ['collecting', 'draining']));
            if (! self::switchWindow()) {
                $pending->where('w.state', '!=', 'qualified');
            }
            $pending = $pending->orderByRaw("CASE w.state WHEN 'qualified' THEN 0 WHEN 'observing' THEN 1 ELSE 2 END")
                ->orderBy('w.updated_at')->orderBy('w.cycle_id')->limit($limit)->get(['w.*']);
            foreach ($pending as $cycle) {
                if (microtime(true) >= $until || ! $lock->isOwnedByCurrentProcess()) {
                    return $counts;
                }
                $this->process($cycle, $counts);
            }
            if (self::intakeWindow()) {
                $week = now(self::ZONE)->toDateString();
                foreach ($this->candidates->eligibleHeads($week) as $head) {
                    if (! self::intakeWindow() || $counts['scheduled'] >= $limit || microtime(true) >= $until || ! $lock->isOwnedByCurrentProcess()) {
                        break;
                    }
                    if (DB::table('weekly_tournament_cycles')->where('market_key', $head->market_key)->whereIn('state', self::OPEN)->exists()) {
                        continue;
                    }
                    try {
                        $cycle = $this->create($head, $week);
                    } catch (Throwable $error) {
                        report($error);
                        $counts['errors']++;

                        continue;
                    }
                    if ($cycle !== null) {
                        $counts['scheduled']++;
                        $this->process($cycle, $counts);
                    }
                }
            }

            return $counts;
        } finally {
            $lock->release();
        }
    }

    private function create(object $head, string $week): ?object
    {
        $report = json_decode($head->report, true, flags: JSON_THROW_ON_ERROR);
        $latest = MarketFeature::query()->where('exchange', $report['exchange'])->where('symbol', $report['symbol'])
            ->where('period', $report['period'])->where('version', FeatureEngine::VERSION)
            ->where('available_at_ms', '<=', now()->getTimestampMs())->max('available_at_ms');
        $id = (string) Str::uuid7();
        $created = DB::transaction(function () use ($head, $id, $week, $latest, $report): bool {
            $current = DB::table('intelligence_heads')->where('market_key', $head->market_key)->lockForUpdate()->first();
            if (($current->model_id ?? null) !== $head->model_id || ! self::intakeWindow()) {
                return false;
            }

            return DB::table('weekly_tournament_cycles')->insertOrIgnore([
                'cycle_id' => $id, 'market_key' => $head->market_key, 'week_start' => $week, 'state' => 'pending',
                'incumbent_id' => $head->model_id, 'dataset_id' => $head->dataset_id, 'reason' => 'scheduled',
                'as_of_ms' => max((int) $latest, (int) $report['trained_as_of_ms']), 'created_at' => now(), 'updated_at' => now(),
            ]) === 1;
        });

        return $created ? DB::table('weekly_tournament_cycles')->where('cycle_id', $id)->first() : null;
    }

    private function process(object $cycle, array &$counts): void
    {
        try {
            $counts['processed']++;
            $head = DB::table('intelligence_heads')->where('market_key', $cycle->market_key)->value('model_id');
            if ($head !== $cycle->incumbent_id) {
                self::advance($cycle, 'blocked', 'incumbent_changed');

                return;
            }
            if ($cycle->state === 'qualified') {
                $this->models->activateWeekly($cycle->cycle_id);

                return;
            }
            if ($cycle->state === 'observing') {
                $detail = $this->shadows->inspect($cycle->session_id);
                $verdict = WeeklyQualification::verdict($detail);
                if ($verdict === 'qualified' && (($detail['manifest']['weekly_cycle'] ?? null) !== $cycle->cycle_id
                    || $detail['manifest']['run_id'] !== $cycle->run_id || ! WeeklyQualification::fresh($detail['manifest']))) {
                    $verdict = 'stale_or_unmatched_evidence';
                }
                $state = $verdict === 'qualified' ? 'qualified' : 'retained';
                self::advance($cycle, $state, $verdict, WeeklyQualification::summary($detail));

                return;
            }
            if ($cycle->week_start < now(self::ZONE)->subHours(6)->startOfWeek(6)->toDateString()) {
                self::advance($cycle, 'blocked', 'weekly_dispatch_window_expired');

                return;
            }
            if ($cycle->state === 'evaluating') {
                $this->review($cycle);

                return;
            }
            $this->start($cycle);
        } catch (BuildPaused) {
            $this->defer($cycle, 'waiting_for_feature_snapshot');
        } catch (Throwable $error) {
            report($error);
            $counts['errors']++;
            $current = DB::table('weekly_tournament_cycles')->where('cycle_id', $cycle->cycle_id)->first();
            if ($current && $current->state === $cycle->state && $current->attempts === $cycle->attempts) {
                self::advance($cycle, $cycle->attempts >= 2 ? 'blocked' : $cycle->state,
                    $cycle->state.'_verification_failed', ['failure' => $error::class]);
            }
        }
    }

    private function defer(object $cycle, string $reason): void
    {
        if ($cycle->reason !== $reason) {
            self::advance($cycle, $cycle->state, $reason);
        } else {
            DB::table('weekly_tournament_cycles')->where('cycle_id', $cycle->cycle_id)->where('state', $cycle->state)
                ->update(['updated_at' => now()]);
        }
    }

    private function start(object $cycle): void
    {
        $key = $cycle->market_key;
        $source = $this->datasets->manifest($cycle->dataset_id);
        if (! $this->candidates->stillSelected($source) || $cycle->as_of_ms <= KnowledgeWindow::fromMs(now()->getTimestampMs())) {
            self::advance($cycle, 'blocked', 'source_expired_or_no_longer_selected');

            return;
        }
        if (DB::table('tournament_distributed_runs')->where('active_market_key', $key)->exists()
            || DB::table('tournament_distributed_runs')->whereNotNull('active_market_key')->count() >= DistributedTournament::MAX_ACTIVE_RUNS) {
            $this->defer($cycle, 'waiting_for_tournament_capacity');

            return;
        }
        if ($cycle->as_of_ms > $source['as_of_ms']) {
            $source = $this->builder->build($source['exchange'], $source['symbol'], $source['period'],
                new SemanticLabels(config('intelligence.horizon'), config('intelligence.lookback')),
                $source['schema'], $source['schema'] === 'custom' ? $source['keys'] : [],
                fromMs: KnowledgeWindow::trainingFromMs(), toMs: $cycle->as_of_ms, asOfMs: $cycle->as_of_ms,
                deadline: microtime(true) + 120, generation: hash('sha256', self::POLICY.'|'.$cycle->cycle_id));
            DB::table('weekly_tournament_cycles')->where('cycle_id', $cycle->cycle_id)->update(['dataset_id' => $source['dataset_id']]);
        }
        $request = $this->distributed->requestEligible($source['dataset_id'], 2400, false, $cycle);
        if (isset($request['reason'])) {
            self::advance($cycle, 'skipped', $request['reason']);
        }
    }

    private function review(object $cycle): void
    {
        $run = $this->reports->readRun($cycle->run_id);
        if ($run === null || $run['row']->status !== 'completed') {
            self::advance($cycle, 'blocked', 'tournament_incomplete');

            return;
        }
        $plan = $this->requirement->assess($run, 'action', $this->requirement->context([$cycle->market_key]));
        $algorithm = $run['report']['tasks']['action']['research_leader'] ?? null;
        $data = ['leader' => $algorithm, 'outcome' => $run['report']['tasks']['outcome']['research_leader'] ?? null,
            'report' => $run['row']->report_sha256, 'plan' => $plan['state']];
        if (DB::table('fair_shadow_sessions')->where('run_id', $cycle->run_id)->where('target', 'action')->exists()) {
            // A manually published session for this run keeps its original authority.
            self::advance($cycle, 'retained', 'existing_manual_shadow_research_only', $data);

            return;
        }
        if ($plan['state'] === 'active') {
            $this->defer($cycle, 'existing_shadow_no_duplicate');

            return;
        }
        if (in_array($plan['state'], ['not_required', 'not_applicable'], true)) {
            self::advance($cycle, 'retained', $algorithm === null ? 'no_confirmed_challenger' : 'incumbent_won_tournament', $data);

            return;
        }
        if ($plan['state'] !== 'required' || ! WeeklyAction::supports($algorithm) || ! $this->candidates->stillSelected($run['manifest'])) {
            self::advance($cycle, 'blocked', 'unverified_or_ineligible_challenger', $data);

            return;
        }
        if (DB::table('fair_shadow_sessions')->whereNotNull('active_key')->count() >= FairShadowSession::MAX_SESSIONS) {
            $this->defer($cycle, 'waiting_for_shadow_capacity');

            return;
        }
        $this->shadows->publish($cycle->run_id, 'action', null, '5', $cycle);
    }
}
