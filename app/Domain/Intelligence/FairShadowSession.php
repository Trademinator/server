<?php

namespace App\Domain\Intelligence;

use App\Domain\Features\FeatureEngine;
use App\Domain\MarketData\CandleProvenance;
use App\Domain\MarketData\CandleTimeframe;
use App\Domain\Operations\WorkerRegistry;
use App\Domain\Research\FeatureSchema;
use App\Domain\Research\SemanticLabels;
use App\Helpers\Decimal;
use App\Models\MarketFeature;
use App\Repositories\TickerRepository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/** Prospective, paired evidence. Does not publish a production model or a Client order. */
final class FairShadowSession
{
    public const VERSION = 'fair-shadow-session-v2';

    public const LEGACY_VERSION = 'fair-shadow-session-v1';

    public const MAX_CANDLES = 2400;

    public const MAX_SESSIONS = 8;

    private const OBSERVATION_MS = 5 * 86_400_000;

    private const LIFETIME_MS = 7 * 86_400_000;

    public function __construct(
        private TournamentComparison $comparisons,
        private EvaluatedResearchFit $fits,
        private FairIncumbentComparison $incumbent,
        private ModelStore $models,
        private ProductionTargetSelector $targets,
        private CandleTimeframe $timeframe,
        private TickerRepository $tickers,
        private AlgorithmicLabelSets $sets,
        private FairShadowLabelEvidence $labels,
        private FairShadowPaper $paper,
        private AlgorithmicLabelBuilder $labelBuilder,
    ) {}

    public function defaultCandles(string $period): int
    {
        return min(self::MAX_CANDLES, max(1, intdiv(self::OBSERVATION_MS, $this->timeframe->next(0, $period))));
    }

    /** Release overdue weekly sessions even when a capture or scoring worker has fallen behind. */
    public function closeExpired(?string $id = null): int
    {
        $query = DB::table('fair_shadow_sessions')
            ->whereIn('status', ['collecting', 'draining'])
            ->where('score_until_ms', '<=', now()->getTimestampMs())
            ->where('manifest->version', self::VERSION);
        if ($id !== null) {
            $query->where('session_id', $id);
        }

        return $query->update(['status' => 'closed', 'active_key' => null, 'updated_at' => now()]);
    }

    /** Independently recheck the winning fit at publication and again at activation. */
    public function verifiedSource(string $runId, string $target): array
    {
        $run = DB::table('intelligence_tournament_runs')->where('run_id', $runId)->first();
        if ($run === null || $run->status !== 'completed' || ! is_string($run->report)
            || ! hash_equals($run->report_sha256, hash('sha256', $run->report))
            || ! hash_equals($run->manifest_sha256, hash('sha256', $run->manifest))) {
            throw new RuntimeException('A verified completed fair run is required.');
        }
        $report = json_decode($run->report, true, flags: JSON_THROW_ON_ERROR);
        $manifest = json_decode($run->manifest, true, flags: JSON_THROW_ON_ERROR);
        $task = $report['tasks'][$target] ?? [];
        $leader = $task['research_leader'] ?? null;
        $candidate = is_string($leader) ? ($task['candidates'][$leader] ?? []) : [];
        if (($report['version'] ?? null) !== FairResearchTournament::VERSION
            || ($report['run_id'] ?? null) !== $runId || ($report['run_manifest_sha256'] ?? null) !== $run->manifest_sha256
            || ($report['cohort_sha256'] ?? null) !== $run->cohort_sha256 || ! ($task['complete_evaluation'] ?? false)
            || $leader === null || $leader !== FairTournamentRanking::selectedLeader($task, $target, $manifest)
            || ! ($candidate['eligible'] ?? false) || ! ($candidate['holdout_confirmed'] ?? false)) {
            throw new RuntimeException(($manifest['comparison_version'] ?? null) === DailyTournamentWindows::VERSION && $target === 'action'
                ? 'No confirmed 30-day profit winner for this market.'
                : 'No confirmed validation-selected research leader for this target.');
        }
        $pointer = $candidate['holdout']['evaluated_fit'] ?? [];
        ['artifact' => $fit, 'encoded' => $encoded] = $this->fits->verified($runId, $pointer);
        $cohort = $this->comparisons->load($run->cohort_sha256);
        if (DailyTournamentWindows::applies($cohort) && (($manifest['comparison_version'] ?? null) !== DailyTournamentWindows::VERSION
            || ($manifest['selection_policy'] ?? null) !== DailyTournamentWindows::SELECTION)) {
            throw new RuntimeException('Daily shadow requires matching comparison evidence.');
        }
        $split = $cohort['targets'][$target]['holdout'];
        $plan = $manifest['candidates'][$target][$leader][$candidate['selected_variant']];
        if ($fit['target'] !== $target || $fit['algorithm'] !== $leader || $fit['variant_id'] !== $candidate['selected_variant']
            || $fit['split_sha256'] !== $split['split_sha256']
            || $fit['training_sha256'] !== ComparisonDigest::hash(TournamentComparison::materialize($cohort['rows'], $split['train']))
            || ComparisonDigest::hash($fit['settings']) !== ComparisonDigest::hash($plan['settings'])
            || $fit['seed'] !== $plan['splits'][$split['split_sha256']]['seed']
            || $fit['minimum_probability'] !== $manifest['thresholds'][$target]['minimum_prediction_probability']) {
            throw new RuntimeException('Retained artifact differs from the selected frozen fit.');
        }
        $fee = $cohort['action_label_analysis']['taker_fee'] ?? null;
        if (! is_numeric($fee) || ! is_finite((float) $fee) || $fee < 0 || $fee >= 1
            || ($cohort['targets']['action']['legacy_action_times'] ?? 0) > 0
            || ComparisonDigest::hash($cohort['label_definition']) !== ComparisonDigest::hash((new SemanticLabels(
                $cohort['label_definition']['horizon'], $cohort['label_definition']['lookback']))->metadata())) {
            throw new RuntimeException('A current label contract, explicit Action maturity and frozen taker fee are required.');
        }

        return compact('run', 'cohort', 'manifest', 'candidate', 'leader', 'fit', 'pointer', 'encoded');
    }

    public function publish(string $runId, string $target, ?int $candles, string $slippage, ?object $cycle = null): string
    {
        if (! Str::isUuid($runId) || ! isset(TournamentComparison::TARGETS[$target])
            || ($candles !== null && ($candles < 1 || $candles > self::MAX_CANDLES)) || ! is_numeric($slippage)
            || ! is_finite((float) $slippage) || (float) $slippage < 0 || (float) $slippage > 1000) {
            throw new RuntimeException('Invalid shadow publication parameters.');
        }
        ['run' => $run, 'cohort' => $cohort, 'manifest' => $manifest, 'leader' => $leader,
            'fit' => $fit, 'pointer' => $pointer] = $this->verifiedSource($runId, $target);
        $candles ??= $this->defaultCandles($cohort['period']);
        $pin = $this->incumbent->pin($cohort, $target);
        if ($cycle !== null && ($cycle->incumbent_id !== ($pin['model_id'] ?? null) || $cycle->run_id !== $runId
            || $target !== 'action' || $cycle->market_key !== $run->market_key)) {
            throw new RuntimeException('Weekly incumbent changed before publication.');
        }
        $data = [
            ...($cycle !== null ? ['weekly_cycle' => $cycle->cycle_id,
                'label_profile' => $this->sets->profile($cohort['exchange'], $cohort['symbol'])] : []),
            'version' => self::VERSION, 'run_id' => $runId, 'run_report_sha256' => $run->report_sha256,
            'decision_policy' => SignalDecisionMatrix::VERSION,
            'cohort_sha256' => $run->cohort_sha256, 'target' => $target, 'algorithm' => $leader,
            'fit' => $pointer, 'variant_id' => $fit['variant_id'], 'minimum_probability' => $fit['minimum_probability'],
            'exchange' => $cohort['exchange'], 'symbol' => $cohort['symbol'], 'period' => $cohort['period'],
            'feature_keys' => $cohort['feature_keys'], 'feature_version' => $cohort['feature_version'], 'normalization' => $cohort['normalization'],
            'label_definition' => $cohort['label_definition'], 'action_label_analysis' => $cohort['action_label_analysis'],
            'incumbent' => $pin, 'runtime' => FairCandidateEvaluator::runtime(), 'expected_candles' => $candles,
            'paper' => FairShadowPaper::policy($manifest['thresholds']['action']['balance'] ?? [], $cohort['symbol'], $slippage),
            'qualification' => $cycle !== null ? WeeklyTournament::POLICY : 'research_only_no_production_promotion',
        ];
        $now = now()->getTimestampMs();
        if ($fit['trained_until_ms'] >= $now || $cohort['history_as_of_ms'] >= $now) {
            throw new RuntimeException('Publication must follow all frozen training and holdout evidence.');
        }
        $model = $this->incumbentModel($data, $now);
        $this->verifyIncumbentKnowledge($model, $now);
        foreach ($cohort['rows'] as $row) {
            foreach ($row['feature_weights'] as $weight) {
                if ((float) $weight !== 1.0) {
                    throw new RuntimeException('Nonuniform historical query weights have no comparable forward feature contract.');
                }
            }
        }
        $now = now()->getTimestampMs();
        $last = $this->tickers->latestClosedTimestamp($data['exchange'], $data['symbol'], $data['period'], $now);
        if ($last === null) {
            throw new RuntimeException('No closed candle anchor for prospective observation grid.');
        }
        $first = $this->timeframe->next($this->timeframe->next($last, $data['period']), $data['period']);
        if ($first <= $now || $first > $this->timeframe->next($now, $data['period'])) {
            throw new RuntimeException('Closed candle anchor is stale or inconsistent.');
        }
        $last = $first;
        for ($i = 1; $i < $candles; $i++) {
            $last = $this->timeframe->next($last, $data['period']);
        }
        $deadline = $now + self::LIFETIME_MS;
        $lastClose = $this->timeframe->next($this->timeframe->next($last, $data['period']), $data['period']);
        if ($lastClose >= $deadline) {
            throw new RuntimeException('The shadow needs a valid incumbent and time for the final fill before day seven. Choose fewer candles.');
        }
        $data += ['published_at_ms' => $now, 'first_decision_ms' => $first, 'last_decision_ms' => $last,
            'score_until_ms' => $deadline, 'freshness_policy' => 'capture_before_next_close_without_reconstruction'];
        $lock = Cache::lock('trademinator:fair-shadow:publish', 60);
        if (! $lock->get()) {
            throw new RuntimeException('Another shadow publication is being prepared.');
        }
        try {
            $this->closeExpired();
            $key = ComparisonDigest::hash([$run->market_key, $target]);
            $id = (string) Str::uuid7();
            $bytes = ComparisonDigest::encode($data);
            DB::transaction(function () use ($runId, $run, $target, $key, $id, $pointer, $first, $last, $data, $bytes, $cycle): void {
                $current = DB::table('intelligence_tournament_runs')->where('run_id', $runId)->lockForUpdate()->first(['status', 'report_sha256']);
                if ($current === null || $current->status !== 'completed' || $current->report_sha256 !== $run->report_sha256) {
                    throw new RuntimeException('Source fair run changed during publication.');
                }
                $this->assertCurrent($data, lock: true);
                if (now()->getTimestampMs() >= $first || DB::table('fair_shadow_sessions')->whereNotNull('active_key')->count() >= self::MAX_SESSIONS) {
                    throw new RuntimeException('Shadow publication deadline or active-session limit reached.');
                }
                DB::table('fair_shadow_sessions')->insert([
                    'session_id' => $id, 'run_id' => $runId, 'market_key' => $run->market_key, 'active_key' => $key,
                    'status' => 'collecting', 'target' => $target, 'fit_step_id' => $pointer['step_id'],
                    'manifest_sha256' => hash('sha256', $bytes), 'manifest' => $bytes,
                    'next_decision_ms' => $first, 'last_decision_ms' => $last, 'score_until_ms' => $data['score_until_ms'],
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($cycle !== null) {
                    WeeklyTournament::advance($cycle, 'observing', 'paired_shadow_started',
                        ['challenger' => $data['algorithm'], 'fit' => $pointer['sha256'], 'deadline' => $data['score_until_ms']],
                        ['session_id' => $id]);
                }
            });

            return $id;
        } finally {
            $lock->release();
        }
    }

    /** The actual current published automatic learners must be comparable on the same input. */
    public function verifiedIncumbent(array $manifest): array
    {
        $now = now()->getTimestampMs();
        $model = $this->incumbentModel($manifest, $now);
        $this->verifyIncumbentKnowledge($model, $now);

        return $model;
    }

    private function incumbentModel(array $m, int $decision): array
    {
        $pin = $m['incumbent'];
        if (($pin['status'] ?? null) !== 'pinned') {
            throw new RuntimeException('No published incumbent.');
        }
        foreach (['trained_as_of_ms', 'available_at_ms', 'publication_or_activation_ms'] as $key) {
            if (! is_int($pin[$key] ?? null) || $pin[$key] <= 0 || $pin[$key] >= $decision) {
                throw new RuntimeException('Incumbent chronology is not comparable.');
            }
        }
        $this->assertCurrent($m);
        $model = $this->models->forPrediction($pin['model_id'], $m['target']);
        $definition = $model['label_definition'] ?? [];
        $challenge = $m['label_definition'];
        if (isset($m['weekly_cycle']) && $m['target'] === 'action') {
            $definition = WeeklyAction::labelContract($definition);
            $challenge = WeeklyAction::labelContract($challenge);
        }
        if (! ModelStore::intelligenceReadiness($model)[$m['target']]['ready'] || ($model['normalization'] ?? null) !== $m['normalization']
            || ($model['keys'] ?? null) !== $m['feature_keys'] || ($model['pattern_keys'] ?? []) !== [] || ($model['lead_lag_keys'] ?? []) !== []
            || ($model['trained_as_of_ms'] ?? null) !== $pin['trained_as_of_ms'] || ($model['available_at_ms'] ?? null) !== $pin['available_at_ms']
            || ComparisonDigest::hash($definition) !== ComparisonDigest::hash($challenge)) {
            throw new RuntimeException('Incumbent feature, chronology or label contract not comparable.');
        }
        foreach (['taker_fee', 'history_policy', 'formula'] as $field) {
            if (! isset($model['action_label_analysis'][$field], $m['action_label_analysis'][$field])
                || (string) $model['action_label_analysis'][$field] !== (string) $m['action_label_analysis'][$field]) {
                throw new RuntimeException('Incumbent Action label policy not comparable.');
            }
        }
        if (($model[$m['target']]['algorithmic']['status'] ?? null) !== 'ready') {
            throw new RuntimeException('Incumbent target is not ready.');
        }

        return $model;
    }

    /** Verify all automatic knowledge, including explicit Action maturity, once before publication. */
    private function verifyIncumbentKnowledge(array $model, int $publication): void
    {
        $expected = $model['knowledge_rows'] ?? null;
        if (! is_int($expected) || $expected < 1 || $expected > 1_000_000) {
            throw new RuntimeException('Incumbent knowledge exceeds the publication verification budget.');
        }
        $deadline = hrtime(true) + 30_000_000_000;
        $seen = 0;
        foreach ($this->models->knowledge($model) as $row) {
            $seen++;
            if (hrtime(true) >= $deadline || $seen > $expected) {
                throw new RuntimeException('Incumbent knowledge verification budget exceeded.');
            }
            foreach (['decision_at_ms', 'label_available_at_ms'] as $field) {
                if (! is_int($row[$field] ?? null) || $row[$field] >= $publication) {
                    throw new RuntimeException('Incumbent knowledge chronology is not comparable.');
                }
            }
            if (in_array($row['action_label'] ?? null, TournamentComparison::TARGETS['action'], true)
                && (! is_int($row['action_label_available_at_ms'] ?? null)
                    || $row['action_label_available_at_ms'] >= $publication)) {
                throw new RuntimeException('Incumbent Action label maturity is not verified.');
            }
        }
        if ($seen !== $expected) {
            throw new RuntimeException('Incumbent knowledge count mismatch.');
        }
    }

    private function assertCurrent(array $m, bool $lock = false): void
    {
        if (! $this->incumbentIsCurrent($m, $lock)) {
            throw new RuntimeException('Pinned incumbent changed or disappeared.');
        }
    }

    private function incumbentIsCurrent(array $m, bool $lock = false): bool
    {
        $pin = $m['incumbent'] ?? null;
        if (($pin['status'] ?? null) !== 'pinned' || ! is_string($pin['model_id'] ?? null)
            || ! is_string($pin['artifact_sha256'] ?? null) || ! is_int($pin['publication_or_activation_ms'] ?? null)) {
            return false;
        }
        $query = DB::table(ModelStore::headTable($m['target']).' as h')->join('intelligence_models as m', 'm.model_id', '=', 'h.model_id')
            ->where('h.market_key', ModelStore::marketKey($m['exchange'], $m['symbol'], $m['period']));
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->first(['m.model_id', 'm.sha256', 'm.created_at', 'h.updated_at']);

        return $row !== null && $row->model_id === $pin['model_id'] && hash_equals($row->sha256, $pin['artifact_sha256'])
            && max((int) strtotime($row->created_at), (int) strtotime($row->updated_at)) * 1000 === $pin['publication_or_activation_ms'];
    }

    private function manifest(object $session): array
    {
        if (! hash_equals($session->manifest_sha256, hash('sha256', $session->manifest))) {
            throw new RuntimeException('Shadow session manifest checksum mismatch.');
        }
        $m = json_decode($session->manifest, true, flags: JSON_THROW_ON_ERROR);
        $version = $m['version'] ?? null;
        $balances = FairShadowPaper::isBalanceExecution($m['paper']['execution'] ?? null);
        if (! in_array($version, [self::VERSION, self::LEGACY_VERSION], true)
            || ($version === self::VERSION) !== $balances
            || ($m['run_id'] ?? null) !== $session->run_id
            || ($m['target'] ?? null) !== $session->target || ($m['fit']['step_id'] ?? null) !== $session->fit_step_id
            || $m['last_decision_ms'] !== (int) $session->last_decision_ms || $m['score_until_ms'] !== (int) $session->score_until_ms
            || ModelStore::marketKey($m['exchange'], $m['symbol'], $m['period']) !== $session->market_key
            || $m['feature_version'] !== FeatureEngine::VERSION || $m['normalization'] !== NormalizedVector::VERSION
            || $m['label_definition']['version'] !== SemanticLabels::VERSION) {
            throw new RuntimeException('Shadow session contract mismatch.');
        }

        return $m;
    }

    private function guard(): void
    {
        if (app()->bound(WorkerRegistry::class)) {
            app(WorkerRegistry::class)->guard(force: true);
        }
    }

    /** Account for missed slots explicitly. Never backfill a late prediction. */
    public function capture(string $id): int
    {
        $lock = Cache::lock('trademinator:fair-shadow:capture:'.$id, 240);
        if (! $lock->get()) {
            return 0;
        }
        try {
            $count = 0;
            for ($i = 0; $i < 32; $i++) {
                $session = DB::table('fair_shadow_sessions')->where('session_id', $id)->first();
                if ($session === null || $session->status !== 'collecting') {
                    break;
                }
                $m = $this->manifest($session);
                $decision = (int) $session->next_decision_ms;
                $deadline = $this->timeframe->next($decision, $m['period']);
                $now = now()->getTimestampMs();
                if ($m['version'] === self::VERSION && $now >= $m['score_until_ms']) {
                    $this->closeExpired($id);
                    break;
                }
                if ($now < $decision) {
                    break;
                }
                $point = ['decision_at_ms' => $decision, 'status' => 'missed', 'reason' => 'capture_window_elapsed'];
                if (($m['decision_policy'] ?? null) !== SignalDecisionMatrix::VERSION) {
                    $point['status'] = 'unavailable';
                    $point['reason'] = 'decision_policy_changed';
                } elseif ($now < $deadline) {
                    $query = MarketFeature::query()->where('exchange', $m['exchange'])->where('symbol', $m['symbol'])->where('period', $m['period'])
                        ->where('version', $m['feature_version'])->where('microtimestamp', $this->timeframe->previous($decision, $m['period']));
                    $feature = $query->first();
                    // A minute scheduler may enqueue before the feature worker
                    // finishes. Wait briefly without holding a database lock.
                    $waitUntil = hrtime(true) + 15_000_000_000;
                    while ($feature === null && hrtime(true) < $waitUntil && now()->getTimestampMs() + 500 < $deadline
                        && ! app()->environment('testing')) {
                        $this->guard();
                        usleep(500_000);
                        $feature = $query->first();
                    }
                    if ($feature === null) {
                        break; // Retry next tick, or record an explicit miss.
                    }
                    try {
                        $point = $this->predictPair($session, $m, $feature, $decision);
                    } catch (Throwable $error) {
                        // Preserve missing/incompatible inference explicitly, not a synthetic HOLD result.
                        $point['reason'] = 'pair_unavailable: '.substr($error->getMessage(), 0, 130);
                        $point['status'] = 'unavailable';
                    }
                }
                $this->guard();
                $recorded = now()->getTimestampMs();
                if ($recorded >= $deadline && $point['status'] === 'paired') {
                    $point = ['decision_at_ms' => $decision, 'status' => 'missed', 'reason' => 'inference_finished_after_capture_window'];
                }
                $point['recorded_at_ms'] = $recorded;
                $point['fill_open_ms'] = $deadline;
                $point['decision_policy'] = $m['decision_policy'] ?? 'outcome-action-matrix-v3';
                $bytes = ComparisonDigest::encode($point);
                $written = DB::transaction(function () use ($id, $session, $m, $decision, $deadline, $point, $bytes, $recorded, $lock): bool {
                    $current = DB::table('fair_shadow_sessions')->where('session_id', $id)->lockForUpdate()->first();
                    if ($current === null || $current->status !== 'collecting' || (int) $current->next_decision_ms !== $decision
                        || ! $lock->isOwnedByCurrentProcess() || $current->manifest_sha256 !== $session->manifest_sha256) {
                        return false;
                    }
                    if ($point['status'] === 'paired') {
                        $this->assertCurrent($m, lock: true);
                        if (now()->getTimestampMs() >= $deadline
                            || $point['history_revision'] !== $this->sets->revision($m['exchange'], $m['symbol'], $m['period'])) {
                            return false;
                        }
                    }
                    DB::table('fair_shadow_observations')->insert([
                        'session_id' => $id, 'decision_at_ms' => $decision, 'recorded_at_ms' => $recorded,
                        'status' => $point['status'], 'reason' => $point['reason'], 'evidence_sha256' => hash('sha256', $bytes), 'evidence' => $bytes,
                    ]);
                    $cancelled = $point['reason'] === 'decision_policy_changed';
                    $changes = [
                        'next_decision_ms' => $deadline,
                        'status' => $cancelled ? 'cancelled' : ($decision === (int) $current->last_decision_ms ? 'draining' : 'collecting'),
                        'updated_at' => now(),
                    ];
                    if ($cancelled) {
                        $changes['active_key'] = null;
                    }
                    DB::table('fair_shadow_sessions')->where('session_id', $id)->update($changes);

                    return true;
                });
                if (! $written) {
                    break;
                }
                $count++;
                if ($now < $deadline) {
                    break;
                }
            }

            return $count;
        } finally {
            $lock->release();
        }
    }

    private function predictPair(object $session, array $m, MarketFeature $feature, int $decision): array
    {
        if (ComparisonDigest::hash($m['runtime']) !== ComparisonDigest::hash(FairCandidateEvaluator::runtime())
            || $decision <= $m['published_at_ms'] || $decision <= $m['fit']['trained_until_ms']
            || $feature->available_at_ms !== $decision || ($feature->payload['version'] ?? null) !== $m['feature_version']
            || (int) ($feature->payload['microtimestamp'] ?? -1) !== $feature->microtimestamp
            || (int) ($feature->payload['available_at_ms'] ?? -1) !== $decision) {
            throw new RuntimeException('Feature availability or evaluator runtime mismatch.');
        }
        $vector = FeatureSchema::vector($feature->payload, $m['feature_keys']);
        if ($vector === null) {
            throw new RuntimeException('Missing point-in-time features.');
        }
        $vector = NormalizedVector::from($vector, $m['feature_keys']);
        $candle = $this->bar($m, $feature->microtimestamp, $decision);
        if ($candle === null) {
            throw new RuntimeException('Decision candle is missing or not an original closed candle.');
        }
        $revision = $this->sets->revision($m['exchange'], $m['symbol'], $m['period']);
        $model = $this->incumbentModel($m, $decision);
        $fit = $this->fits->load($session->run_id, $m['fit']);
        if ($fit['target'] !== $m['target'] || $fit['algorithm'] !== $m['algorithm'] || $fit['variant_id'] !== $m['variant_id']) {
            throw new RuntimeException('Challenger fit identity mismatch.');
        }
        $definition = AlgorithmRegistry::current()->research($m['algorithm'], $m['target']);
        $start = hrtime(true);
        $probs = $definition->probabilities($fit['state'], [['vector' => $vector, 'feature_weights' => [], 'decision_at_ms' => $decision]],
            $m['target'], $fit['settings']);
        if (! array_is_list($probs) || count($probs) !== 1) {
            throw new RuntimeException('Invalid challenger distribution.');
        }
        $challenger = FairTournamentMetrics::prediction(TournamentComparison::TARGETS[$m['target']], $probs[0], $fit['minimum_probability']);
        $challengerMs = (hrtime(true) - $start) / 1e6;
        $start = hrtime(true);
        $baseline = [];
        foreach (TournamentComparison::TARGETS as $target => $classes) {
            $minimumProbability = $m['minimum_probability'];
            try {
                $source = $model;
                if ($target !== $m['target']) {
                    $other = DB::table(ModelStore::headTable($target))
                        ->where('market_key', ModelStore::marketKey($m['exchange'], $m['symbol'], $m['period']))->first();
                    if (! $other || strtotime($other->updated_at) * 1000 >= $decision) {
                        $baseline[$target] = FairTournamentMetrics::prediction($classes, [], $minimumProbability);
                        $baseline[$target]['inference_reason'] = 'no_comparable_incumbent';

                        continue;
                    }
                    if ($other->model_id !== $model['model_id']) {
                        $source = $this->models->forPrediction($other->model_id, $target);
                        if ($source['keys'] !== $m['feature_keys'] || $source['available_at_ms'] >= $decision
                            || ($source['lead_lag_keys'] ?? []) !== [] || ($source['pattern_keys'] ?? []) !== []) {
                            $baseline[$target] = FairTournamentMetrics::prediction($classes, [], $minimumProbability);
                            $baseline[$target]['inference_reason'] = 'incompatible_context';

                            continue;
                        }
                    }
                }
                $learner = $this->targets->forTarget($source, $target);
                if ($target !== $m['target']) {
                    $minimumProbability = $learner->minimumConfidence();
                }
                $p = $learner->predict($source, ['vector' => $vector, 'weights' => []], $decision);
            } catch (Throwable $error) {
                if ($target === 'action' || $target === $m['target']) {
                    throw $error;
                }
                report($error);
                $p = SignalAbstention::outcome('optional_outcome_unavailable');
            }
            $baseline[$target] = FairTournamentMetrics::prediction($classes, ($p['reason'] ?? null) === 'supported' ? $p['votes'] : [], $minimumProbability);
            $baseline[$target]['inference_reason'] = $p['reason'] ?? null;
        }
        if ($revision !== $this->sets->revision($m['exchange'], $m['symbol'], $m['period'])) {
            throw new RuntimeException('History changed during pair inference.');
        }
        $incumbentMs = (hrtime(true) - $start) / 1e6;
        $replacement = $baseline;
        $replacement[$m['target']] = $challenger;

        return ['decision_at_ms' => $decision, 'status' => 'paired', 'reason' => null,
            'feature_sha256' => ComparisonDigest::hash($feature->payload), 'vector_sha256' => ComparisonDigest::hash($vector),
            'decision_candle_sha256' => ComparisonDigest::hash($candle), 'history_revision' => $revision,
            'challenger_prediction_ms' => round($challengerMs, 1), 'incumbent_pair_prediction_ms' => round($incumbentMs, 1),
            'incumbent' => $baseline[$m['target']], 'challenger' => $challenger,
            'incumbent_other_target' => $baseline[$m['target'] === 'action' ? 'outcome' : 'action'],
            'paper_actions' => ['incumbent' => self::action($baseline), 'challenger' => self::action($replacement)]];
    }

    private static function action(array $pair): string
    {
        if (! ($pair['action']['supported'] ?? false)
            || ! in_array($pair['action']['predicted'] ?? null, ['buy', 'hodl', 'sell'], true)) {
            return 'hodl';
        }

        return SignalDecisionMatrix::decide($pair['action']['predicted']);
    }

    private function bar(array $m, int $stamp, int $asOf): ?array
    {
        foreach ($this->tickers->streamHistory($m['exchange'], $m['symbol'], $m['period'], $stamp, $stamp) as $time => $bar) {
            $bar['microtimestamp'] = (int) $time;
            if ((int) $time !== $stamp || CandleProvenance::method($bar) !== null
                || CandleProvenance::availableAt($bar, $m['period']) > $asOf) {
                return null;
            }
            foreach (['open', 'close'] as $key) {
                if (! is_numeric($bar[$key] ?? null) || ! is_finite((float) $bar[$key]) || $bar[$key] <= 0) {
                    return null;
                }
            }

            return $bar;
        }

        return null;
    }

    /** Reconstruct the order at the first future open. Only earlier closed candles inform sizing. */
    private function paperBar(array $m, array $point, int $asOf): ?array
    {
        $stamp = $point['fill_open_ms'];
        if ($m['version'] === self::LEGACY_VERSION) {
            $bar = $this->bar($m, $stamp, $asOf);

            return $bar === null ? null : [
                'open' => Decimal::normalize($bar['open']), 'close' => Decimal::normalize($bar['close']),
                'candle_sha256' => ComparisonDigest::hash($bar),
            ];
        }
        $period = $m['period'];
        if ($this->timeframe->next($stamp, $period) > $asOf) {
            return null;
        }
        $decision = $point['decision_at_ms'];
        if ($stamp !== $this->timeframe->next($decision, $period)) {
            throw new RuntimeException('Invalid prospective execution window.');
        }
        $start = $this->timeframe->previous($this->timeframe->previous($decision, $period), $period);
        $expected = $start;
        $prior = [];
        foreach ($this->tickers->streamHistory($m['exchange'], $m['symbol'], $period, $start, $stamp) as $time => $bar) {
            $bar['microtimestamp'] = $time;
            if ($time !== $expected || CandleProvenance::method($bar) !== null
                || CandleProvenance::availableAt($bar, $period) > ($time === $stamp ? $asOf : $stamp)) {
                return null;
            }
            try {
                $candle = TournamentBalanceComparison::executionCandle($bar);
            } catch (RuntimeException) {
                return null;
            }
            if ($time === $stamp) {
                return TournamentBalanceComparison::executionFrame($candle, $prior, $stamp, $decision)
                    + ['candle_sha256' => ComparisonDigest::hash($bar), 'prior_sha256' => ComparisonDigest::hash($prior)];
            }
            $prior[] = $candle;
            $expected = $this->timeframe->next($time, $period);
        }

        return null;
    }

    private function evidence(object $row): array
    {
        if (! hash_equals($row->evidence_sha256, hash('sha256', $row->evidence))) {
            throw new RuntimeException('Shadow evidence checksum mismatch.');
        }

        return json_decode($row->evidence, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Refresh independent Action evidence at most daily per active session.
     * Retain one stable cutoff across bounded resumable slices. This uses the
     * existing canonical label pipeline, never trains a production model.
     */
    public function refreshLabels(string $id): bool
    {
        $lock = Cache::lock('trademinator:fair-shadow:labels:'.$id, 240);
        if (! $lock->get()) {
            return false;
        }
        try {
            $session = DB::table('fair_shadow_sessions')->where('session_id', $id)->first();
            if ($session === null || $session->target !== 'action' || ! in_array($session->status, ['collecting', 'draining'], true)
                || (int) $session->next_label_build_ms > now()->getTimestampMs()) {
                return false;
            }
            $m = $this->manifest($session);
            $now = now()->getTimestampMs();
            if ($now >= $m['score_until_ms']) {
                return false;
            }
            $hasPending = DB::table('fair_shadow_observations as o')->leftJoin('fair_shadow_labels as l', function ($join) {
                $join->on('l.session_id', '=', 'o.session_id')->on('l.decision_at_ms', '=', 'o.decision_at_ms');
            })->where('o.session_id', $id)->where('o.status', 'paired')->whereNull('l.session_id')->exists();
            if (! $hasPending) {
                return false;
            }
            $fee = app(PublishedTakerFee::class)->for($m['exchange'], $m['symbol']);
            if ($fee === null || (string) $fee !== (string) $m['action_label_analysis']['taker_fee']) {
                return false;
            }
            $cutoff = $session->label_build_as_of_ms === null ? $now : (int) $session->label_build_as_of_ms;
            if ($session->label_build_as_of_ms === null) {
                // Avoid rebuilding for each new candle. A verified same-day
                // canonical set is sufficient until the next refresh cadence.
                $set = $this->labels->actionSet($m, $now);
                if ($set !== null && $set['as_of_ms'] >= $cutoff - 86400000) {
                    DB::table('fair_shadow_sessions')->where('session_id', $id)->whereIn('status', ['collecting', 'draining'])
                        ->update(['next_label_build_ms' => min($now + 86400000, max($now + 900000, $set['as_of_ms'] + 86400000)), 'updated_at' => now()]);

                    return false;
                }
                $this->guard();
                $updated = DB::table('fair_shadow_sessions')->where('session_id', $id)->whereIn('status', ['collecting', 'draining'])
                    ->whereNull('label_build_as_of_ms')->update(['label_build_as_of_ms' => $cutoff, 'updated_at' => now()]);
                if ($updated !== 1) {
                    return false;
                }
            }
            $this->guard();
            if (! $lock->isOwnedByCurrentProcess()) {
                return false;
            }
            try {
                $this->labelBuilder->build($m['exchange'], $m['symbol'], $m['period'], $cutoff, deadline: microtime(true) + 120);
            } catch (BuildPaused) {
                return false; // Stable cutoff/checkpoint will resume on a later tick.
            }
            $this->guard();
            if ($lock->isOwnedByCurrentProcess()) {
                DB::table('fair_shadow_sessions')->where('session_id', $id)->whereIn('status', ['collecting', 'draining'])
                    ->where('label_build_as_of_ms', $cutoff)->update([
                        'label_build_as_of_ms' => null, 'next_label_build_ms' => now()->getTimestampMs() + 86400000, 'updated_at' => now(),
                    ]);
            }

            return true;
        } finally {
            $lock->release();
        }
    }

    /** Independent label and next-open paper price evidence; no late predictions. */
    public function score(string $id): int
    {
        $lock = Cache::lock('trademinator:fair-shadow:score:'.$id, 700);
        if (! $lock->get()) {
            return 0;
        }
        try {
            $session = DB::table('fair_shadow_sessions')->where('session_id', $id)->first();
            if ($session === null || ! in_array($session->status, ['collecting', 'draining'], true)) {
                return 0;
            }
            $m = $this->manifest($session);
            $now = now()->getTimestampMs();
            if ($m['version'] === self::VERSION && $now >= $m['score_until_ms']) {
                $this->closeExpired($id);

                return 0;
            }
            $weeklyDeadline = $m['version'] === self::VERSION ? $m['score_until_ms'] : null;
            $asOf = min($now, $m['score_until_ms']);
            $pending = DB::table('fair_shadow_observations as o')->leftJoin('fair_shadow_labels as l', function ($join) {
                $join->on('l.session_id', '=', 'o.session_id')->on('l.decision_at_ms', '=', 'o.decision_at_ms');
            })->where('o.session_id', $id)->where('o.status', 'paired')->whereNull('l.session_id')
                ->orderBy('o.decision_at_ms')->limit(self::MAX_CANDLES)->get(['o.*']);
            $set = $m['target'] === 'action' && $pending->isNotEmpty() ? $this->labels->actionSet($m, $asOf) : null;
            $count = 0;
            foreach ($pending as $row) {
                $point = $this->evidence($row);
                $revision = $this->sets->revision($m['exchange'], $m['symbol'], $m['period']);
                $label = $this->labels->label($m, $point, $set, $asOf);
                if ($label === null || $label['available_at_ms'] > $asOf
                    || $revision !== $this->sets->revision($m['exchange'], $m['symbol'], $m['period'])) {
                    continue;
                }
                $label += ['decision_at_ms' => $point['decision_at_ms'], 'observation_sha256' => $row->evidence_sha256,
                    'history_revision' => $revision, 'as_of_ms' => $asOf, 'scored_at_ms' => now()->getTimestampMs()];
                $bytes = ComparisonDigest::encode($label);
                $this->guard();
                $count += $this->commitEvidence($id, $lock, $weeklyDeadline, 'fair_shadow_labels', [
                    'session_id' => $id, 'decision_at_ms' => $point['decision_at_ms'], 'status' => $label['status'],
                    'available_at_ms' => $label['available_at_ms'], 'scored_at_ms' => $label['scored_at_ms'],
                    'evidence_sha256' => hash('sha256', $bytes), 'evidence' => $bytes,
                ]);
            }
            $unmarked = DB::table('fair_shadow_observations as o')->leftJoin('fair_shadow_paper_bars as b', function ($join) {
                $join->on('b.session_id', '=', 'o.session_id')->on('b.decision_at_ms', '=', 'o.decision_at_ms');
            })->where('o.session_id', $id)->whereNull('b.session_id')->orderBy('o.decision_at_ms')->limit(self::MAX_CANDLES)->get(['o.*']);
            foreach ($unmarked as $row) {
                $point = $this->evidence($row);
                $stamp = $point['fill_open_ms'];
                if ($point['status'] === 'paired' && $stamp <= $point['recorded_at_ms']) {
                    throw new RuntimeException('Paper fill would precede the recorded prediction.');
                }
                $revision = $this->sets->revision($m['exchange'], $m['symbol'], $m['period']);
                $bar = $this->paperBar($m, $point, $asOf);
                if ($bar === null || $revision !== $this->sets->revision($m['exchange'], $m['symbol'], $m['period'])) {
                    continue;
                }
                if ($point['status'] === 'paired' && ! $this->sets->unchangedThrough($m['exchange'], $m['symbol'], $m['period'],
                    $asOf, $point['history_revision'], $revision)) {
                    continue;
                }
                $evidence = ['decision_at_ms' => $point['decision_at_ms'], 'fill_open_ms' => $stamp,
                    ...$bar, 'observation_sha256' => $row->evidence_sha256,
                    'history_revision' => $revision, 'as_of_ms' => $asOf];
                $bytes = ComparisonDigest::encode($evidence);
                $this->guard();
                $count += $this->commitEvidence($id, $lock, $weeklyDeadline, 'fair_shadow_paper_bars', [
                    'session_id' => $id, 'decision_at_ms' => $point['decision_at_ms'], 'recorded_at_ms' => now()->getTimestampMs(),
                    'evidence_sha256' => hash('sha256', $bytes), 'evidence' => $bytes,
                ]);
            }
            if ($lock->isOwnedByCurrentProcess()) {
                DB::transaction(function () use ($id, $m, $now, $lock): void {
                    $control = DB::table('fair_shadow_sessions')->where('session_id', $id)->lockForUpdate()->first(['status']);
                    if ($control === null || $control->status !== 'draining' || ! $lock->isOwnedByCurrentProcess()) {
                        return;
                    }
                    $paired = DB::table('fair_shadow_observations')->where('session_id', $id)->where('status', 'paired')->count();
                    $labels = DB::table('fair_shadow_labels')->where('session_id', $id)->count();
                    $bars = DB::table('fair_shadow_paper_bars')->where('session_id', $id)->count();
                    if ($now >= $m['score_until_ms'] || ($labels === $paired && $bars === $m['expected_candles'])) {
                        DB::table('fair_shadow_sessions')->where('session_id', $id)
                            ->update(['status' => 'closed', 'active_key' => null, 'updated_at' => now()]);
                    }
                });
            }

            return $count;
        } finally {
            $lock->release();
        }
    }

    private function commitEvidence(string $id, $lock, ?int $weeklyDeadline, string $table, array $row): int
    {
        return DB::transaction(function () use ($id, $lock, $weeklyDeadline, $table, $row): int {
            $current = DB::table('fair_shadow_sessions')->where('session_id', $id)->lockForUpdate()->first(['status']);
            if ($weeklyDeadline !== null && now()->getTimestampMs() >= $weeklyDeadline) {
                return 0;
            }
            if ($current === null || ! in_array($current->status, ['collecting', 'draining'], true) || ! $lock->isOwnedByCurrentProcess()) {
                return 0;
            }

            return DB::table($table)->insertOrIgnore($row);
        });
    }

    public function inspect(string $id): array
    {
        $session = DB::table('fair_shadow_sessions')->where('session_id', $id)->first();
        if ($session === null) {
            throw new RuntimeException('Shadow session missing.');
        }
        $m = $this->manifest($session);
        $points = $digests = $bars = [];
        $ledger = hash_init('sha256');
        $weekly = isset($m['weekly_cycle']);
        $expected = $m['first_decision_ms'];
        $revision = $this->sets->revision($m['exchange'], $m['symbol'], $m['period']);
        $integrity = true;
        $captureLag = [];
        $counts = ['paired' => 0, 'missed' => 0, 'unavailable' => 0, 'scored' => 0, 'invalid_labels' => 0];
        foreach (DB::table('fair_shadow_observations')->where('session_id', $id)->orderBy('decision_at_ms')->cursor() as $row) {
            $p = $this->evidence($row);
            if ($p['decision_at_ms'] !== $expected || $p['decision_at_ms'] !== (int) $row->decision_at_ms
                || $p['decision_at_ms'] > $m['last_decision_ms'] || $p['status'] !== $row->status
                || $p['recorded_at_ms'] !== (int) $row->recorded_at_ms
                || $p['fill_open_ms'] !== $this->timeframe->next($expected, $m['period'])
                || ($p['decision_policy'] ?? 'outcome-action-matrix-v3') !== ($m['decision_policy'] ?? 'outcome-action-matrix-v3')) {
                throw new RuntimeException('Shadow observation grid or metadata mismatch.');
            }
            if ($p['status'] === 'paired') {
                if ($p['recorded_at_ms'] < $expected || $p['recorded_at_ms'] >= $p['fill_open_ms']
                    || $expected <= $m['published_at_ms']) {
                    throw new RuntimeException('Shadow observation freshness violation.');
                }
                $captureLag[] = $p['recorded_at_ms'] - $expected;
                $integrity = $integrity && $this->sets->unchangedThrough($m['exchange'], $m['symbol'], $m['period'], $expected, $p['history_revision'], $revision);
            }
            $expected = $p['fill_open_ms'];
            $points[$p['decision_at_ms']] = $p;
            hash_update($ledger, 'prediction:'.$row->evidence_sha256);
            $digests[$p['decision_at_ms']] = $row->evidence_sha256;
            $counts[$p['status']]++;
        }
        $observations = ['incumbent' => [], 'challenger' => []];
        foreach (DB::table('fair_shadow_labels')->where('session_id', $id)->orderBy('decision_at_ms')->cursor() as $row) {
            $label = $this->evidence($row);
            hash_update($ledger, 'label:'.$row->evidence_sha256);
            if ($weekly && ($label['decision_at_ms'] !== (int) $row->decision_at_ms || $label['status'] !== $row->status
                || $label['available_at_ms'] !== (int) $row->available_at_ms || $label['scored_at_ms'] !== (int) $row->scored_at_ms
                || $label['available_at_ms'] > $label['as_of_ms'] || $label['as_of_ms'] > $label['scored_at_ms']
                || $label['scored_at_ms'] >= $m['score_until_ms'] || $label['scored_at_ms'] > now()->getTimestampMs())) {
                throw new RuntimeException('Weekly label metadata or scoring window changed.');
            }
            $p = $points[$label['decision_at_ms']] ?? null;
            if ($p === null || $p['status'] !== 'paired' || $label['observation_sha256'] !== $digests[$label['decision_at_ms']]) {
                throw new RuntimeException('Orphan or mismatched paired label.');
            }
            if ($label['status'] !== 'scored') {
                $counts['invalid_labels']++;

                continue;
            }
            if ($label['available_at_ms'] <= $p['recorded_at_ms'] || $label['scored_at_ms'] < $label['available_at_ms']) {
                throw new RuntimeException('Shadow label chronology violation.');
            }
            $integrity = $integrity && $this->sets->unchangedThrough($m['exchange'], $m['symbol'], $m['period'],
                $label['as_of_ms'], $label['history_revision'], $revision);
            $counts['scored']++;
            foreach ($observations as $arm => &$items) {
                $items[] = ['decision_at_ms' => $p['decision_at_ms'], 'actual' => $label['actual'], ...$p[$arm]];
            }
            unset($items);
        }
        foreach (DB::table('fair_shadow_paper_bars')->where('session_id', $id)->orderBy('decision_at_ms')->cursor() as $row) {
            $bar = $this->evidence($row);
            hash_update($ledger, 'bar:'.$row->evidence_sha256);
            if ($weekly && ($bar['decision_at_ms'] !== (int) $row->decision_at_ms
                || $bar['as_of_ms'] < $this->timeframe->next($bar['fill_open_ms'], $m['period'])
                || $bar['as_of_ms'] > $row->recorded_at_ms || $row->recorded_at_ms >= $m['score_until_ms']
                || $row->recorded_at_ms > now()->getTimestampMs())) {
                throw new RuntimeException('Weekly fill is outside the evidence window.');
            }
            if (($digests[$bar['decision_at_ms']] ?? null) !== $bar['observation_sha256']) {
                throw new RuntimeException('Orphan or mismatched paper bar.');
            }
            $integrity = $integrity && $this->sets->unchangedThrough($m['exchange'], $m['symbol'], $m['period'],
                $bar['as_of_ms'], $bar['history_revision'], $revision);
            $bars[$bar['decision_at_ms']] = $bar;
        }
        $metrics = [];
        foreach ($observations as $arm => $items) {
            $metrics[$arm] = FairTournamentMetrics::summarize($items, $m['target'], TournamentComparison::TARGETS[$m['target']]);
            unset($metrics[$arm]['trace']);
        }
        $paired = ['both_supported' => 0, 'challenger_only_supported' => 0, 'incumbent_only_supported' => 0,
            'neither_supported' => 0, 'challenger_only_correct' => 0, 'incumbent_only_correct' => 0];
        foreach ($observations['challenger'] as $i => $a) {
            $b = $observations['incumbent'][$i];
            $paired[match (true) {
                $a['supported'] && $b['supported'] => 'both_supported',
                $a['supported'] => 'challenger_only_supported',
                $b['supported'] => 'incumbent_only_supported',
                default => 'neither_supported',
            }]++;
            $ac = $a['supported'] && $a['actual'] === $a['predicted'];
            $bc = $b['supported'] && $b['actual'] === $b['predicted'];
            $paired['challenger_only_correct'] += (int) ($ac && ! $bc);
            $paired['incumbent_only_correct'] += (int) ($bc && ! $ac);
        }
        $pending = $counts['paired'] - $counts['scored'] - $counts['invalid_labels'];
        $paper = $this->paper->replay($points, $bars, $m['paper']);
        $all = count($points) === $m['expected_candles'];
        $complete = $integrity && $session->status !== 'cancelled' && $all && $counts['paired'] === $m['expected_candles']
            && $counts['scored'] === $m['expected_candles'] && $paper['marked_candles'] === $m['expected_candles'];

        $current = $this->incumbentIsCurrent($m);
        $policyCurrent = ($m['decision_policy'] ?? null) === SignalDecisionMatrix::VERSION
            && ($m['paper']['decision_policy'] ?? null) === SignalDecisionMatrix::VERSION;
        // A concurrent history revision requires a fresh inspection before qualification.
        $currentRevision = $this->sets->revision($m['exchange'], $m['symbol'], $m['period']);
        if ($m['version'] === self::VERSION) {
            $canCompare = $m['target'] === 'action' && $complete && $current && $policyCurrent
                && $currentRevision === $revision && $session->status === 'closed';
            $paper['comparison'] = $canCompare ? FairShadowPaper::comparison($paper['accounts']) : null;
        }
        $relativeQuality = RelativePrimaryQuality::prospective(
            $m['target'], $metrics, complete: $complete, current: $current,
            integrity: $integrity && $currentRevision === $revision, policyCurrent: $policyCurrent,
        );

        if ($m['version'] === self::VERSION && $m['target'] === 'action' && $relativeQuality['status'] === 'equal') {
            $relativeQuality['reason'] = 'equal_directional_precision';
        }

        return ['session_id' => $id, 'status' => $session->status, 'manifest' => $m,
            'closed_incomplete' => $session->status === 'closed' && ! $complete,
            'counts' => [...$counts, 'pending_labels' => $pending, 'unrecorded_candles' => $m['expected_candles'] - count($points)],
            'label_refresh' => ['in_progress_as_of_ms' => $session->label_build_as_of_ms, 'next_due_ms' => $session->next_label_build_ms],
            'capture_completeness' => $counts['paired'] / $m['expected_candles'], 'label_completeness' => $counts['scored'] / $m['expected_candles'],
            'paired_metrics' => $metrics, 'paired_counts' => $paired,
            'score_delta' => is_numeric($metrics['challenger']['score']) && is_numeric($metrics['incumbent']['score'])
                ? $metrics['challenger']['score'] - $metrics['incumbent']['score'] : null,
            'capture_lag_ms' => ['maximum' => $captureLag === [] ? null : max($captureLag),
                'mean' => $captureLag === [] ? null : array_sum($captureLag) / count($captureLag)],
            'ledger_sha256' => hash_final($ledger),
            'history_integrity_current' => $integrity && $currentRevision === $revision,
            'pending_label_basis' => $pending > 0 && in_array($session->status, ['collecting', 'draining'], true) ? ($m['target'] === 'action' ? 'await_independent_compatible_finalized_action_label_set' : 'await_independent_closed_outcome_horizon') : null,
            'paper' => $paper, 'complete_paired_evidence' => $complete,
            'incumbent_still_current' => $current, 'relative_quality' => $relativeQuality,
            'qualification' => $m['qualification'] ?? 'research_only_no_production_promotion', 'production_eligible' => false];
    }

    public function stop(string $id): bool
    {
        return DB::table('fair_shadow_sessions')->where('session_id', $id)->whereIn('status', ['collecting', 'draining'])
            ->update(['status' => 'cancelled', 'active_key' => null, 'updated_at' => now()]) === 1;
    }
}
