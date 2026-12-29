<?php

namespace App\Domain\Intelligence;

use App\Domain\Commercial\MarketDemand;
use App\Domain\Features\FeatureEngine;
use App\Domain\Operations\ActionLog;
use App\Domain\Research\FeatureSchema;
use App\Jobs\RecordMarketSignal;
use App\Models\MarketFeed;
use Closure;
use Composer\InstalledVersions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Rubix\ML\Classifiers\RandomForest;
use RuntimeException;
use Throwable;

final class ModelStore
{
    public const ACTION_REJECTIONS = ['holdout_failed', 'no_eligible_k', 'insufficient_action_history', 'insufficient_directional_evidence'];

    /** Only a diagnostic. Never resolve a model ID from a rejected build. */
    public function rejectionReason(string $key): ?string
    {
        $attempt = $this->latestReports([$key], true)->get($key);
        $reason = $attempt['action']['reason'] ?? null;

        return ($attempt['status'] ?? null) === 'abstaining'
            && ($attempt['action']['status'] ?? null) === 'abstaining'
            && in_array($reason, self::ACTION_REJECTIONS, true) ? $reason : null;
    }

    /** When a daily feed has exhausted older history, retry once per new closed candle.
     * Never retry a quality rejection or compete with a pending history rebuild.
     */
    public function dailyHistoryGeneration(string $exchange, string $symbol): ?string
    {
        $key = self::marketKey($exchange, $symbol, '1d');
        if (DB::table('intelligence_heads')->where('market_key', $key)->exists()) {
            return null;
        }
        $feed = MarketFeed::query()->where('selected_period', '1d')
            ->whereHas('market', fn ($q) => $q->where('symbol', $symbol)
                ->whereHas('exchange', fn ($q) => $q->where('class', $exchange)))
            ->whereHas('market.subscriptions', fn ($q) => $q->where(MarketDemand::forPreparation(...)))
            ->first();
        if (! $feed || ! DB::table('market_history_backfills')->where('market_id', $feed->market_id)
            ->where('period', '1d')->where('status', 'paused')->whereIn('reason', ['no_older_data', 'exchange_history_boundary'])
            ->whereColumn('history_revision', 'trained_revision')->whereNull('build_stage')->whereNull('build_lease_token')->exists()) {
            return null;
        }
        $attempt = $this->latestReports([$key], true)->get($key);
        if (($attempt['status'] ?? null) !== 'abstaining' || ($attempt['action']['status'] ?? null) !== 'abstaining'
            || ($attempt['action']['reason'] ?? null) !== 'insufficient_action_history'
            || ! is_int($attempt['trained_as_of_ms'] ?? null)) {
            return null;
        }
        $now = now()->getTimestampMs();
        $latest = DB::table('market_features')->where('exchange', $exchange)->where('symbol', $symbol)
            ->where('period', '1d')->where('version', FeatureEngine::VERSION)
            ->where('available_at_ms', '<=', $now)->where('available_at_ms', '>', $now - 86_400_000)
            ->where('microtimestamp', '<=', $now - 86_400_000)->max('microtimestamp');

        return $latest !== null && (int) $latest > $attempt['trained_as_of_ms'] ? 'daily-history:'.$latest : null;
    }

    public function __construct(private ProductionModelStorage $payloads) {}

    /** A common envelope holds both targets. Weekly Action embeds its own verified fit. */
    private function storageFor(array $artifact): ProductionModelStorage
    {
        $registry = AlgorithmRegistry::current();
        $outcome = ProductionTargetSelector::storedIdentity($artifact, 'outcome');
        $action = ProductionTargetSelector::storedIdentity($artifact, 'action');
        $weekly = ($artifact['action']['algorithmic']['provenance']['policy'] ?? null) === WeeklyAction::POLICY;
        // Legacy Action remains usable even when the diagnostic Outcome has retired.
        // An unavailable target must never choose the reader for an existing model.
        if (! $registry->supportsProduction('outcome', $outcome)) {
            return $weekly ? $this->payloads : $registry->storage('action', $action);
        }
        $storage = $registry->storage('outcome', $outcome);
        if (! $weekly) {
            $definition = $registry->production('action', $action);
            if ($definition->productionStorage() !== $storage::class || $definition->productionStorageFormat() !== $storage->formatVersion()) {
                throw new InvalidArgumentException('Incompatible target storage formats.');
            }
        }

        return $storage;
    }

    public static function marketKey(string $exchange, string $symbol, string $period): string
    {
        return hash('sha256', "$exchange|$symbol|$period");
    }

    /** Unmarked legacy models use KNN; explicit unknown learners must never reach production. */
    public static function supportsProductionAlgorithms(array $report): bool
    {
        foreach (['outcome', 'action'] as $target) {
            if (! self::supportsProductionTarget($report, $target)) {
                return false;
            }
        }

        return true;
    }

    public static function supportsProductionTarget(array $report, string $target): bool
    {
        $id = ProductionTargetSelector::storedIdentity($report, $target);
        $provenance = $report[$target]['algorithmic']['provenance'] ?? null;
        if (($provenance['policy'] ?? null) === WeeklyAction::POLICY) {
            if ($target !== 'action' || ! WeeklyAction::approved($provenance)) {
                return false;
            }
        } elseif (! ProductionTargetSelector::supports($target, $id)) {
            return false;
        }

        return $provenance === null || (is_array($provenance)
            && ($provenance['version'] ?? null) === 'production-target-v1'
            && ($provenance['target'] ?? null) === $target && ($provenance['algorithm'] ?? null) === $id
            && is_string($provenance['policy'] ?? null) && $provenance['policy'] !== ''
            && ($provenance['dataset_id'] ?? null) === ($report['dataset_id'] ?? null)
            && ($provenance['source_rows_sha256'] ?? null) === ($report['source_rows_sha256'] ?? null)
            && ($provenance['trained_as_of_ms'] ?? null) === ($report['trained_as_of_ms'] ?? null));
    }

    public static function isReadyReport(?array $report): bool
    {
        return $report !== null && ($report['feature_version'] ?? null) === FeatureEngine::VERSION
            && FeatureSchema::modelCompatible($report)
            && self::rubixCompatible($report)
            && self::supportsProductionTarget($report, 'action')
            && ($report['action']['status'] ?? null) === 'ready'
            && ($report['validation_version'] ?? null) === IntelligenceTrainer::VERSION
            && ($report['trained_as_of_ms'] ?? 0) > 0;
    }

    /** Check current eligibility and the model header without hydrating knowledge sidecars. */
    public function currentUnavailableReason(string $id, string $expectedHash, ?array $report): ?string
    {
        if ($report !== null && ! self::supportsProductionTarget($report, 'action')) {
            return 'unsupported_model_algorithm';
        }
        if (! self::isReadyReport($report)) {
            return 'model_not_ready';
        }

        $path = $this->path($id);
        if (! is_file($path)) {
            return 'model_artifact_missing';
        }
        if (! is_readable($path)) {
            return 'model_artifact_unreadable';
        }
        $actualHash = @hash_file('sha256', $path);
        if ($actualHash === false) {
            return 'model_artifact_unreadable';
        }

        return hash_equals($expectedHash, $actualHash) ? null : 'model_checksum_mismatch';
    }

    /** @return array<string, array{ready: bool, reason: string}> */
    public static function knnReadiness(?array $report): array
    {
        return self::intelligenceReadiness($report);
    }

    public static function intelligenceReadiness(?array $report): array
    {
        $unavailable = match (true) {
            $report === null => 'no_model',
            ! self::rubixCompatible($report) => 'model_version_mismatch',
            ($report['feature_version'] ?? null) !== FeatureEngine::VERSION => 'model_version_mismatch',
            ($report['validation_version'] ?? null) !== IntelligenceTrainer::VERSION => 'model_version_mismatch',
            ! FeatureSchema::modelCompatible($report) => 'model_schema_outdated',
            ($report['trained_as_of_ms'] ?? 0) <= 0 => 'model_not_ready',
            default => null,
        };

        $outcomeStatus = $report['outcome']['status'] ?? null;
        $outcomeReason = $report['outcome']['reason'] ?? 'outcome_model_unavailable';
        $actionStatus = $report['action']['status'] ?? null;
        $actionReason = $report['action']['reason'] ?? 'action_model_unavailable';
        $reasons = [
            'outcome' => $outcomeStatus === 'ready'
                ? 'validated' : ($outcomeReason === 'validated' ? 'outcome_model_unavailable' : $outcomeReason),
            'action' => $actionStatus === 'ready'
                ? 'validated' : ($actionReason === 'validated' ? 'action_model_unavailable' : $actionReason),
        ];
        $readiness = [];
        foreach ($reasons as $name => $reason) {
            $reason = $unavailable ?? (self::supportsProductionTarget($report, $name) ? $reason : 'unsupported_model_algorithm');
            $readiness[$name] = ['ready' => $reason === 'validated', 'reason' => $reason];
        }

        return $readiness;
    }

    public static function rubixCompatible(array $report): bool
    {
        return ($report['rubix_ml_major'] ?? null) === \Rubix\ML\VERSION;
    }

    private function requireCompatibleRubix(array $report, string $id): void
    {
        if (! self::rubixCompatible($report)) {
            throw new ModelRebuildRequired($id);
        }
    }

    public function path(string $id): string
    {
        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException('Model ID must be a UUID.');
        }

        return rtrim(config('intelligence.path'), '/').'/'.$id.'.model';
    }

    public function knowledgePath(string $id): string
    {
        return $this->payloads->knowledgePath($id);
    }

    public function humanKnowledgePath(string $id, string $source): string
    {
        return $this->payloads->humanKnowledgePath($id, $source);
    }

    public function coinGeckoPath(string $id): string
    {
        return substr($this->path($id), 0, -strlen('.model')).'.coingecko-rf';
    }

    public function coinGeckoEstimator(array $artifact): ?RandomForest
    {
        $bundle = $artifact['coingecko_insight'] ?? [];
        if (($bundle['status'] ?? null) !== 'validated') {
            return null;
        }
        $this->requireCompatibleRubix($artifact, (string) $artifact['model_id']);
        $digest = $bundle['estimator_sha256'] ?? null;
        $path = $this->coinGeckoPath((string) $artifact['model_id']);
        $bytes = is_file($path) ? file_get_contents($path) : false;
        if (! is_string($digest) || $bytes === false || ! hash_equals($digest, hash('sha256', $bytes))) {
            throw new RuntimeException('CoinGecko forest sidecar is missing or corrupt.');
        }
        $forest = unserialize($bytes);
        if (! $forest instanceof RandomForest) {
            throw new RuntimeException('Invalid CoinGecko forest artifact.');
        }

        return $forest;
    }

    /** Recheck the optional guard inside the transaction before publication can commit. */
    public function save(array $artifact, ?Closure $beforeCommit = null): array
    {
        return $this->persist($artifact, $beforeCommit);
    }

    /** The activation and its decision are committed with the same head update. */
    public function activateWeekly(string $cycleId): array
    {
        $qualification = app(WeeklyQualification::class);
        $approval = $qualification->authorize($cycleId);
        $source = $approval['model'];
        $artifact = WeeklyAction::activate($source, $approval['session'], $approval['fit'], $approval['holdout']);
        $artifact['knowledge'] = $this->knowledge($source);
        foreach (['action', 'outcome'] as $target) {
            $artifact[$target]['human']['knowledge'] = $this->humanKnowledge($source, $target);
        }
        $artifact['coingecko_insight']['estimator'] = $this->coinGeckoEstimator($source);

        return $this->persist($artifact, null, function (string $id, ?array $current) use ($qualification, $approval): void {
            $qualification->commit($id, $current, $approval);
        });
    }

    private function persist(array $artifact, ?Closure $beforeCommit, ?Closure $qualified = null): array
    {
        if (! self::supportsProductionAlgorithms($artifact)) {
            throw new InvalidArgumentException('Cannot publish an unsupported production algorithm.');
        }
        if (! FeatureSchema::modelCompatible($artifact)) {
            throw new InvalidArgumentException('Cannot publish model with obsolete feature schema.');
        }
        $persistenceStarted = hrtime(true);
        $buildStarted = $artifact['build_performance']['started_monotonic_ns'] ?? null;
        unset($artifact['build_performance']['started_monotonic_ns']);
        $id = (string) Str::uuid7();
        $artifact['model_id'] = $id;
        $artifact['created_at'] = now()->toIso8601String();
        $storage = $this->storageFor($artifact);
        $artifact['format_version'] = $storage->formatVersion();
        $artifact['rubix_ml_major'] = \Rubix\ML\VERSION;
        $artifact['rubix_ml_version'] = InstalledVersions::getPrettyVersion('rubix/ml');
        $path = $this->path($id);
        if (! is_dir(dirname($path)) && ! mkdir(dirname($path), 0700, true)) {
            throw new RuntimeException('Cannot create private model directory.');
        }

        $sidecars = [...$storage->paths($id), $this->coinGeckoPath($id)];
        try {
            $storage->publish($id, $artifact);
            // Persist the compact optional forest separately, keeping model metadata
            // and the report free of estimator objects during HTTP reads.
            if (($artifact['coingecko_insight']['estimator'] ?? null) instanceof RandomForest) {
                $forestFile = $this->coinGeckoPath($id);
                $forestBytes = serialize($artifact['coingecko_insight']['estimator']);
                if (file_put_contents($forestFile.'.tmp', $forestBytes, LOCK_EX) !== strlen($forestBytes)
                    || ! chmod($forestFile.'.tmp', 0600) || ! rename($forestFile.'.tmp', $forestFile)) {
                    throw new RuntimeException('Cannot publish CoinGecko forest.');
                }
                $artifact['coingecko_insight']['estimator_sha256'] = hash('sha256', $forestBytes);
            }
            unset($artifact['coingecko_insight']['estimator']);
            $bytes = serialize($artifact);
            $report = $artifact;
            unset($report['weekly_action_fit'], $report['patterns'], $report['lead_lag']['models'], $report['knowledge_sha256']);
            unset(
                $report['human_guidance']['estimator'], $report['candle_guidance']['estimator'],
                $report['outcome']['human']['estimator'], $report['action']['human']['estimator'],
            );
            $report['patterns'] = $artifact['patterns']['report'];
            if (file_put_contents($path.'.tmp', $bytes, LOCK_EX) !== strlen($bytes)
                || ! chmod($path.'.tmp', 0600) || ! rename($path.'.tmp', $path)) {
                throw new RuntimeException('Cannot publish intelligence model.');
            }
            DB::transaction(function () use ($id, $artifact, $bytes, $report, $beforeCommit, $qualified): void {
                $beforeCommit?->__invoke();
                $key = self::marketKey($artifact['exchange'], $artifact['symbol'], $artifact['period']);
                DB::table('intelligence_models')->insert([
                    'model_id' => $id, 'dataset_id' => $artifact['dataset_id'], 'market_key' => $key,
                    'status' => $artifact['status'], 'generation_key' => $artifact['generation_key'] ?? null, 'sha256' => hash('sha256', $bytes),
                    'report' => json_encode($report, JSON_THROW_ON_ERROR), 'created_at' => now(),
                ]);
                $head = DB::table('intelligence_heads')->where('market_key', $key)->lockForUpdate()->first();
                $previous = $head === null ? null : $this->report($head->model_id);
                $promote = $qualified !== null || ModelPromotionPolicy::mayPromote($artifact, $previous);
                // A weekly Action switch never moves the independently elected forecast.
                $promoteOutcome = false;
                if ($qualified === null && self::intelligenceReadiness($report)['outcome']['ready']) {
                    $forecast = DB::table('intelligence_outcome_heads')->where('market_key', $key)->lockForUpdate()->first();
                    $prior = $forecast ? $this->report($forecast->model_id) : null;
                    $promoteOutcome = ModelPromotionPolicy::mayPromoteOutcome($report, $prior);
                }
                if ($qualified === null && $promote && self::isReadyReport($previous)
                    && DB::table('weekly_tournament_cycles')->where('market_key', $key)
                        ->where('incumbent_id', $head->model_id)->whereIn('state', WeeklyTournament::OPEN)->exists()) {
                    // A concurrent refresh can finish, but may not silently change a healthy paired baseline.
                    $promote = false;
                }
                if ($promote || $promoteOutcome) {
                    // Validate all persisted sidecars and checksums before atomically
                    // moving the active head, never just the in-memory artifact.
                    $this->verify($id);
                }
                $beforeCommit?->__invoke();
                if ($promote) {
                    $qualified?->__invoke($id, $previous);
                    DB::table('intelligence_heads')->upsert([
                        'market_key' => $key, 'model_id' => $id, 'updated_at' => now(),
                    ], ['market_key'], ['model_id', 'updated_at']);
                }
                if ($promoteOutcome) {
                    DB::table('intelligence_outcome_heads')->upsert([
                        'market_key' => $key, 'model_id' => $id, 'outcome_id' => self::outcomeId($id), 'updated_at' => now(),
                    ], ['market_key'], ['model_id', 'outcome_id', 'updated_at']);
                }
                if ($promote || $promoteOutcome) {
                    DB::afterCommit(function () use ($artifact): void {
                        try {
                            RecordMarketSignal::wake($artifact['exchange'], $artifact['symbol'], $artifact['period']);
                        } catch (Throwable $error) {
                            report($error);
                        }
                    });
                }
            });
        } catch (Throwable $error) {
            foreach ([$path, ...$sidecars] as $file) {
                foreach ([$file.'.tmp', $file] as $candidate) {
                    if (is_file($candidate)) {
                        unlink($candidate);
                    }
                }
            }
            throw $error;
        }

        $persistenceMs = (int) round((hrtime(true) - $persistenceStarted) / 1_000_000);
        $report['build_performance']['stages']['persistence_ms'] = $persistenceMs;
        $report['build_performance']['total_ms'] = is_int($buildStarted)
            ? (int) round((hrtime(true) - $buildStarted) / 1_000_000)
            : array_sum($report['build_performance']['stages'] ?? []);
        DB::table('intelligence_models')->where('model_id', $id)->update([
            'report' => json_encode($report, JSON_THROW_ON_ERROR),
        ]);

        $performance = $report['build_performance'] ?? [];
        $stages = $performance['stages'] ?? [];
        app(ActionLog::class)->write('intelligence.build.completed', [
            'model_id' => $id, 'dataset_id' => $artifact['dataset_id'], 'exchange' => $artifact['exchange'],
            'symbol' => $artifact['symbol'], 'period' => $artifact['period'], 'status' => $artifact['status'],
            'reason' => $artifact['reason'] ?? null, 'knowledge_rows' => $artifact['knowledge_rows'] ?? 0,
            'total_ms' => $performance['total_ms'] ?? 0,
            'dataset_ms' => $stages['dataset_ms'] ?? 0, 'patterns_ms' => $stages['patterns_ms'] ?? 0,
            'lead_lag_ms' => $stages['lead_lag_ms'] ?? 0, 'knn_tuning_ms' => $stages['knn_tuning_ms'] ?? 0,
            'holdout_ms' => $stages['holdout_ms'] ?? 0, 'human_guidance_ms' => $stages['human_guidance_ms'] ?? 0,
            'candle_guidance_ms' => $stages['candle_guidance_ms'] ?? 0, 'persistence_ms' => $persistenceMs,
            'feature_replay_ms' => $performance['feature_replay']['duration_ms'] ?? 0,
            'feature_rows' => $performance['feature_replay']['rows_processed'] ?? 0,
            'feature_chunks' => $performance['feature_replay']['chunks'] ?? 0,
            'outcome' => 'completed',
        ]);

        return $report;
    }

    public function generation(string $key): ?array
    {
        $id = DB::table('intelligence_models')->where('generation_key', $key)->value('model_id');

        return $id === null ? null : $this->report($id);
    }

    public function report(string $id): array
    {
        $this->path($id);
        $record = DB::table('intelligence_models')->where('model_id', $id)->first();
        if ($record === null) {
            throw new InvalidArgumentException('Unknown intelligence model.');
        }

        return json_decode($record->report, true, flags: JSON_THROW_ON_ERROR);
    }

    public function load(string $id): array
    {
        $artifact = $this->loadArtifact($id);
        $this->storageFor($artifact)->hydrate($artifact);

        return $artifact;
    }

    public function current(string $exchange, string $symbol, string $period): ?array
    {
        $id = DB::table('intelligence_heads')->where('market_key', self::marketKey($exchange, $symbol, $period))->value('model_id');

        return $id === null ? null : $this->load($id);
    }

    /** Load a pinned model while keeping KNN knowledge in streamed sidecars. */
    public function forPrediction(string $id, string $target = 'action'): array
    {
        return $this->loadArtifact($id, $target);
    }

    public static function outcomeId(string $package): string
    {
        return \Ramsey\Uuid\Uuid::uuid5(\Ramsey\Uuid\Uuid::NAMESPACE_URL, 'trademinator:outcome:'.$package)->toString();
    }

    public static function headTable(string $target): string
    {
        return match ($target) {
            'action' => 'intelligence_heads',
            'outcome' => 'intelligence_outcome_heads',
        };
    }

    public function currentForPrediction(string $exchange, string $symbol, string $period): ?array
    {
        $id = DB::table('intelligence_heads')->where('market_key', self::marketKey($exchange, $symbol, $period))->value('model_id');

        return $id === null ? null : $this->loadArtifact($id);
    }

    /**
     * Read the published model report without deserializing the model artifact.
     * Safe for memory-bounded HTTP requests; inference remains in queue workers.
     */
    public function currentReport(string $exchange, string $symbol, string $period): ?array
    {
        $json = DB::table('intelligence_heads as heads')
            ->join('intelligence_models as models', 'models.model_id', '=', 'heads.model_id')
            ->where('heads.market_key', self::marketKey($exchange, $symbol, $period))
            ->value('models.report');

        return $json === null ? null : json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    /** The scheduler refreshes either target without changing live eligibility. */
    public function refreshReport(string $exchange, string $symbol, string $period): ?array
    {
        $action = $this->currentReport($exchange, $symbol, $period);
        $forecast = DB::table('intelligence_outcome_heads')
            ->where('market_key', self::marketKey($exchange, $symbol, $period))->value('model_id');
        if ($forecast === null || $forecast === ($action['model_id'] ?? null)) {
            return $action;
        }
        $outcome = $this->report($forecast);

        return ! $action || $outcome['trained_as_of_ms'] < ($action['trained_as_of_ms'] ?? 0) ? $outcome : $action;
    }

    /** Read the latest completed training attempt for diagnostics without changing the production head. */
    public function latestReport(string $exchange, string $symbol, string $period): ?array
    {
        $key = self::marketKey($exchange, $symbol, $period);

        return $this->latestReports([$key])->get($key);
    }

    /**
     * Project only fields needed by dashboard cards and readiness totals.
     *
     * Do this in SQL: fetching a complete JSON report and then removing fields
     * in PHP still allocates the potentially multi-megabyte decoded structure.
     * The full report remains stored and available to detail/diagnostic callers.
     */
    public static function readinessReportSql(string $column): string
    {
        // Only internal, trusted column expressions are passed by callers.
        // Preserve JSON types: unquoting converts MariaDB's JSON null to the
        // string "null", breaking schema fallback and provenance comparisons.
        $sql = <<<'SQL'
JSON_OBJECT(
    'model_id', JSON_EXTRACT(__REPORT__, '$.model_id'),
    'exchange', JSON_EXTRACT(__REPORT__, '$.exchange'),
    'symbol', JSON_EXTRACT(__REPORT__, '$.symbol'),
    'period', JSON_EXTRACT(__REPORT__, '$.period'),
    'dataset_id', JSON_EXTRACT(__REPORT__, '$.dataset_id'),
    'source_rows_sha256', JSON_EXTRACT(__REPORT__, '$.source_rows_sha256'),
    'status', JSON_EXTRACT(__REPORT__, '$.status'),
    'reason', JSON_EXTRACT(__REPORT__, '$.reason'),
    'feature_version', JSON_EXTRACT(__REPORT__, '$.feature_version'),
    'validation_version', JSON_EXTRACT(__REPORT__, '$.validation_version'),
    'rubix_ml_major', JSON_EXTRACT(__REPORT__, '$.rubix_ml_major'),
    'trained_as_of_ms', JSON_EXTRACT(__REPORT__, '$.trained_as_of_ms'),
    'keys', JSON_EXTRACT(__REPORT__, '$.keys'),
    'training_data', JSON_OBJECT('schema', JSON_EXTRACT(__REPORT__, '$.training_data.schema')),
    'outcome', JSON_OBJECT(
        'schema', JSON_EXTRACT(__REPORT__, '$.outcome.schema'),
        'status', JSON_EXTRACT(__REPORT__, '$.outcome.status'),
        'reason', JSON_EXTRACT(__REPORT__, '$.outcome.reason'),
        'algorithmic', JSON_OBJECT('status', JSON_EXTRACT(__REPORT__, '$.outcome.algorithmic.status'),
            'algorithm', JSON_EXTRACT(__REPORT__, '$.outcome.algorithmic.algorithm'),
            'provenance', JSON_EXTRACT(__REPORT__, '$.outcome.algorithmic.provenance')),
        'human', JSON_OBJECT('status', JSON_EXTRACT(__REPORT__, '$.outcome.human.status'))
    ),
    'action', JSON_OBJECT(
        'schema', JSON_EXTRACT(__REPORT__, '$.action.schema'),
        'status', JSON_EXTRACT(__REPORT__, '$.action.status'),
        'reason', JSON_EXTRACT(__REPORT__, '$.action.reason'),
        'algorithmic', JSON_OBJECT('status', JSON_EXTRACT(__REPORT__, '$.action.algorithmic.status'),
            'algorithm', JSON_EXTRACT(__REPORT__, '$.action.algorithmic.algorithm'),
            'provenance', JSON_EXTRACT(__REPORT__, '$.action.algorithmic.provenance')),
        'human', JSON_OBJECT('status', JSON_EXTRACT(__REPORT__, '$.action.human.status'))
    )
)
SQL;

        // Explicitly embed the feature-key array as JSON on SQLite.
        if (DB::connection()->getDriverName() === 'sqlite') {
            $sql = str_replace(
                "'keys', JSON_EXTRACT(__REPORT__, '$.keys')",
                "'keys', JSON(JSON_EXTRACT(__REPORT__, '$.keys'))",
                $sql
            );
        }

        return str_replace('__REPORT__', $column, $sql);
    }

    /**
     * The owner and evaluation lists need more than readiness, but never
     * candidate/fold arrays, traces, knowledge, or other large report sections.
     * Project only the stored metadata and small summaries used by these views.
     * Individual model details still load the original immutable report.
     */
    public static function listingReportSql(string $column): string
    {
        $paths = [
            'model_id', 'dataset_id', 'source_rows_sha256', 'exchange', 'symbol', 'period', 'status', 'reason',
            'feature_version', 'validation_version', 'rubix_ml_major', 'trained_as_of_ms',
            'keys', 'knowledge_rows', 'k', 'action_k', 'settings', 'action_label_analysis',
            'training_data', 'build_performance', 'outcome.schema', 'action.schema',
        ];
        foreach (['outcome', 'action'] as $target) {
            foreach (['status', 'reason', 'algorithmic.status', 'algorithmic.reason',
                'algorithmic.algorithm', 'algorithmic.k', 'algorithmic.diagnostics', 'algorithmic.provenance', 'algorithmic.settings',
                'human.status', 'human.reason'] as $field) {
                $paths[] = $target.'.'.$field;
            }
        }
        $pairs = array_map(static fn (string $path): string => "'$path', JSON_EXTRACT($column, '$.$path')", $paths);
        // These bounded report sections have a stable schema. Strip their
        // large candidate, fold and trace arrays in one pass per section,
        // rather than scanning the original JSON separately for every metric.
        $sections = [
            'selection', 'action_selection', 'outcome.algorithmic.selection', 'action.algorithmic.selection',
            'holdout', 'action_holdout', 'outcome.algorithmic.holdout', 'action.algorithmic.holdout',
            'action.human.holdout',
        ];
        foreach ($sections as $path) {
            $pairs[] = "'$path', JSON_REMOVE(JSON_EXTRACT($column, '$.$path'), '$.candidates', '$.folds', '$.trace', '$.confusion', '$.per_class', '$.baseline.per_class', '$.ordinal')";
        }
        // A missing K in a legacy report is different from an explicitly null
        // selected K. Preserve this distinction without loading selection arrays.
        foreach (['k', 'action_k', 'outcome.algorithmic.k', 'action.algorithmic.k'] as $path) {
            $exists = DB::connection()->getDriverName() === 'sqlite'
                ? "JSON_TYPE($column, '$.$path') IS NOT NULL"
                : "JSON_CONTAINS_PATH($column, 'one', '$.$path')";
            $pairs[] = "'__present.$path', $exists";
        }

        // Chunk the flat projection into small objects on both drivers.
        // JSON_ARRAY preserves nested typed fields and explicit nulls.
        $parts = array_map(static fn (array $chunk): string => 'JSON_OBJECT('.implode(', ', $chunk).')',
            array_chunk($pairs, 40));

        return 'JSON_ARRAY('.implode(', ', $parts).')';
    }

    public static function decodeListingReport(string $json): array
    {
        $fields = array_merge(...json_decode($json, true, flags: JSON_THROW_ON_ERROR));
        $report = [];
        foreach ($fields as $path => $value) {
            if (str_starts_with($path, '__present.') || ($value === null && ! ($fields['__present.'.$path] ?? false))) {
                continue;
            }
            data_set($report, $path, $value);
        }

        return $report;
    }

    /** @return Collection<string, array> Latest completed reports, including candidates that were not promoted. */
    public function latestReports(array $marketKeys, bool $readinessOnly = false): Collection
    {
        $reports = collect();
        foreach (array_chunk(array_values(array_unique($marketKeys)), 100) as $keys) {
            $query = null;
            foreach ($keys as $key) {
                // Stop at the first indexed row instead of comparing every historical model.
                $latest = DB::table('intelligence_models')->select('market_key', 'model_id', 'created_at')
                    ->where('market_key', $key)->orderByDesc('created_at')->orderByDesc('model_id')->limit(1);
                if ($readinessOnly) {
                    $latest->selectRaw(self::readinessReportSql('report').' as report');
                } else {
                    $latest->addSelect('report');
                }
                $branch = DB::query()->fromSub($latest, 'latest_model');
                $query = $query === null ? $branch : $query->unionAll($branch);
            }
            foreach ($query->get() as $row) {
                $reports->put($row->market_key, array_replace(
                    json_decode($row->report, true, flags: JSON_THROW_ON_ERROR),
                    ['model_id' => $row->model_id, 'created_at' => $row->created_at]
                ));
            }
        }

        return $reports;
    }

    public function knowledge(array $artifact): iterable
    {
        return $this->storageFor($artifact)->knowledge($artifact);
    }

    public function humanKnowledge(array $artifact, string $source): iterable
    {
        return $this->storageFor($artifact)->humanKnowledge($artifact, $source);
    }

    /** Verify all three knowledge digests without growing the PHP heap with rows. */
    public function verify(string $id): void
    {
        $artifact = $this->loadArtifact($id);
        $this->storageFor($artifact)->verify($artifact);
        $this->coinGeckoEstimator($artifact);
    }

    private function loadArtifact(string $id, string $target = 'action'): array
    {
        $path = $this->path($id);
        $record = DB::table('intelligence_models')->where('model_id', $id)->first();
        if ($record === null) {
            throw new ModelUnavailable($id, 'model_record_missing');
        }
        if (! is_file($path)) {
            throw new ModelUnavailable($id, 'model_artifact_missing');
        }
        $bytes = is_readable($path) ? @file_get_contents($path) : false;
        if ($bytes === false) {
            throw new ModelUnavailable($id, 'model_artifact_unreadable');
        }
        if (! hash_equals($record->sha256, hash('sha256', $bytes))) {
            throw new ModelUnavailable($id, 'model_checksum_mismatch');
        }
        // Check independently stored JSON before any old Rubix __unserialize() can run.
        $report = json_decode($record->report, true, flags: JSON_THROW_ON_ERROR);
        if (! self::supportsProductionTarget($report, $target)) {
            throw new ModelUnavailable($id, 'unsupported_model_algorithm');
        }
        $this->requireCompatibleRubix($report, $id);
        // Only our private artifacts, authenticated by the independently stored DB digest, are decoded.
        // Never accept arbitrary uploaded or user-supplied serialized models.
        $artifact = unserialize($bytes);
        if (! is_array($artifact) || ! ($target === 'outcome' ? $this->payloads : $this->storageFor($report))->supportsFormat(is_string($artifact['format_version'] ?? null) ? $artifact['format_version'] : null)
            || ($artifact['model_id'] ?? null) !== $id) {
            throw new RuntimeException('Unsupported intelligence artifact.');
        }
        if (! self::supportsProductionTarget($artifact, $target)) {
            throw new ModelUnavailable($id, 'unsupported_model_algorithm');
        }
        $this->requireCompatibleRubix($artifact, $id);
        if ($target === 'action' && ($artifact['action']['algorithmic']['provenance']['policy'] ?? null) === WeeklyAction::POLICY) {
            try {
                WeeklyAction::restore($artifact)->verify($artifact);
            } catch (Throwable) {
                throw new ModelUnavailable($id, 'qualified_action_fit_invalid');
            }
        }

        return $artifact;
    }
}
