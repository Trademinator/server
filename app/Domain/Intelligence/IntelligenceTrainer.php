<?php

namespace App\Domain\Intelligence;

use App\Domain\Features\FeatureEngine;
use App\Domain\Operations\ActionLog;
use App\Domain\Research\DatasetStore;
use App\Domain\Research\FeatureSchema;
use App\Domain\Research\SemanticLabels;
use Closure;
use Generator;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class IntelligenceTrainer
{
    // Rubix 3 changes numeric feature typing and serialized estimator state.
    public const VERSION = 'm6-outcome-action-rubix-weighted-knn-v8';

    public function __construct(
        private DatasetStore $datasets,
        private ModelStore $models,
        private PatternTrainer $patterns,
        private LeadLagIntelligence $leadLag,
        private ProductionAlgorithm $algorithm,
        private ProductionTargetSelector $targets,
        private HumanCandleKnn $candleKnn,
        private HumanGuidance $humanOutcome,
        private CoinGeckoInsight $coinGeckoInsight,
    ) {}

    public function train(string $dataset, ?float $deadline = null, ?string $generation = null,
        array $buildPerformance = [], array $schemaSelection = [], ?Closure $beforePublish = null,
        ?ProductionTargetPair $selectedTargets = null): array
    {
        // Resolve both targets before reading the dataset or acquiring training leases.
        $selectedTargets ??= $this->targets->forTraining();
        $selectedTargets->assertApproved();
        $deadline ??= microtime(true) + TrainingRuntime::jobTimeout();
        $preparationDeadline = TrainingRuntime::algorithmDeadline($deadline);
        $buildPerformance['started_at'] ??= now()->toIso8601String();
        $buildPerformance['started_monotonic_ns'] ??= hrtime(true);
        $buildPerformance['stages'] ??= [];

        $datasetLoadStarted = hrtime(true);
        [$manifest, $datasetRows] = $this->datasets->open($dataset);
        $selectedTargets = $this->targets->forMarket($selectedTargets,
            $this->models->currentReport($manifest['exchange'], $manifest['symbol'], $manifest['period']));
        $outcomeLearner = $selectedTargets->outcome;
        $actionLearner = $selectedTargets->action;
        $buildPerformance['stages']['dataset_ms'] = (int) ($buildPerformance['stages']['dataset_ms'] ?? 0)
            + $this->elapsedMs($datasetLoadStarted);
        if ($manifest['feature_version'] !== FeatureEngine::VERSION
            || $manifest['label_definition']['version'] !== SemanticLabels::VERSION) {
            throw new InvalidArgumentException('Intelligence requires current Outcome labels; build fresh knowledge.');
        }
        // The previous Full manifest contained 27 KNN columns. It is never
        // legal to train a newly named Full model from that frozen vector.
        if (! in_array($manifest['schema'] ?? null, ['core', 'technical', 'enhanced', 'full', 'custom'], true)
            || ! FeatureSchema::modelCompatible(['outcome' => ['schema' => $manifest['schema']],
                'keys' => $manifest['keys'] ?? []])) {
            throw new InvalidArgumentException('Obsolete intelligence feature schema; rebuild the dataset before training.');
        }
        if ($manifest['as_of_ms'] > now()->getTimestampMs()) {
            throw new InvalidArgumentException('Knowledge cutoff cannot be in the future.');
        }

        KnowledgeWindow::days();
        $window = KnowledgeWindow::trainingMetadata($manifest['as_of_ms']);
        $snapshotRows = count($datasetRows);
        $ageExcluded = 0;
        $rows = TrainingRows::from($this->projectRows($datasetRows, $manifest, $window['from_ms'], $ageExcluded,
            $preparationDeadline));
        $this->checkDeadline($preparationDeadline, 'Intelligence row preparation');
        if (count($rows) === 0) {
            throw new InvalidArgumentException('No eligible history in the frozen training dataset.');
        }

        $rowAudit = ['input_rows' => count($rows), 'unique_rows' => count($rows), 'duplicates' => 0];
        $settings = $selectedTargets->sharedSettings ?? $this->algorithm->settings();
        $lock = Cache::lock('trademinator:intelligence:'.ModelStore::marketKey(
            $manifest['exchange'], $manifest['symbol'], $manifest['period']
        ), TrainingRuntime::lockSeconds());
        if (! $lock->get()) {
            throw new RuntimeException('Intelligence training is already running for this market and period.');
        }

        try {
            TrainingRuntime::registerLock($lock);
            $patternSettings = config('intelligence.patterns');
            $sourceRows = count($rows);
            $patternBundle = ['models' => [], 'report' => [], 'version' => PatternCatalog::VERSION];

            $stageStarted = hrtime(true);
            if ($patternSettings['enabled']) {
                $patternPreparationDeadline = TrainingRuntime::algorithmDeadline($deadline);
                $outcomePatternRows = $rows->filter(
                    function (array $row) use ($patternPreparationDeadline): bool {
                        $this->checkDeadline($patternPreparationDeadline, 'Pattern source preparation');

                        return in_array($row['label'] ?? null, SemanticLabels::OUTCOMES, true);
                    }
                );
                $patternRows = $outcomePatternRows->slice(0, (int) floor(count($outcomePatternRows) * 0.4))
                    ->map(static function (array $row) use ($datasetRows): array {
                        $row['patterns'] = $datasetRows->at($row['_dataset_position'])['patterns'];

                        return $row;
                    });
                $this->checkDeadline($patternPreparationDeadline, 'Pattern source preparation');
                if (count($patternRows) > 0) {
                    $patternBundle = $this->patterns->train($patternRows, $patternSettings, $deadline);
                }
                unset($patternRows, $outcomePatternRows);
            }
            $buildPerformance['stages']['patterns_ms'] = $this->elapsedMs($stageStarted);

            $stageStarted = hrtime(true);
            $leadLag = $this->leadLag->prepare($manifest, $rows, $deadline);
            $buildPerformance['stages']['lead_lag_ms'] = $this->elapsedMs($stageStarted);
            $leadLagBundle = $leadLag['bundle'];
            unset($leadLag['bundle']);
            // Patterns remain trained and reported, but are intentionally excluded from every KNN feature vector.
            $candidatePatternKeys = [];
            $patternKnownAt = null;
            $technicalRows = $rows;
            unset($rows);

            $featurePreparationDeadline = TrainingRuntime::algorithmDeadline($deadline);
            $patternTreeSpools = [];
            foreach ($patternBundle['models'] as &$patternModel) {
                $this->checkDeadline($featurePreparationDeadline, 'Intelligence feature preparation');
                $estimator = $patternModel['estimator'] ?? null;
                if ($estimator instanceof SequentialRandomForest) {
                    $patternTreeSpools[] = ['estimator' => $estimator, 'spools' => $estimator->spillTrees()];
                }
                $this->checkDeadline($featurePreparationDeadline, 'Intelligence feature preparation');
            }
            unset($patternModel, $estimator);

            $leadLagSeries = $leadLag['series'];
            unset($leadLag['series']);
            $technicalLeadLagExcluded = $this->applyLeadLag(
                $technicalRows, $leadLagBundle, $leadLagSeries, $featurePreparationDeadline
            );
            $stackedRows = null;
            unset($leadLagSeries, $leadLag);

            $actionLearner->validateRows($this->checkedRows(
                $technicalRows, $featurePreparationDeadline, 'Action feature preparation'
            ));

            $stageStarted = hrtime(true);
            $rows = $technicalRows;
            unset($technicalRows);
            $action = $actionLearner->train($rows, $deadline, ['manifest' => $manifest]);
            $buildPerformance['stages'][$actionLearner->trainingStage()] = $this->elapsedMs($stageStarted);

            $stageStarted = hrtime(true);
            $progress = new HumanTrainingProgress(app(ActionLog::class), $manifest);
            $humanAction = OptionalGuidance::compare(
                'candle', HumanCandleKnn::VERSION, $deadline,
                fn (float $auxiliaryDeadline): array => $this->candleKnn->train(
                    $manifest, $settings, $auxiliaryDeadline, $progress
                ),
                $progress,
                budgetSeconds: 5 * TrainingRuntime::algorithmSeconds()
            );
            $humanAction['bundle']['mode'] = 'human_action_knn';

            $buildPerformance['stages']['candle_guidance_ms'] = $this->elapsedMs($stageStarted);

            $stageStarted = hrtime(true);
            try {
                $outcomeLearner->validateRows($this->checkedRows(
                    $rows, TrainingRuntime::algorithmDeadline($this->informationalDeadline($deadline)), 'Outcome feature preparation'
                ));
                $outcome = $outcomeLearner->train($rows, $this->informationalDeadline($deadline), [
                    'stacked_rows' => $stackedRows, 'pattern_keys' => $candidatePatternKeys,
                    'pattern_known_at' => $patternKnownAt,
                ]);
            } catch (Throwable $error) {
                TrainingRuntime::heartbeat(true);
                app(ActionLog::class)->write('intelligence.outcome.failed', [
                    'reason' => $error::class, 'outcome' => 'skipped',
                ]);
                $outcome = $this->unavailableOutcome('optional_outcome_training_error');
            }
            $patternKeys = $outcome['pattern_keys'] ?? [];
            $patternAblation = $outcome['pattern_ablation'] ?? [];
            $leadLagExcluded = $technicalLeadLagExcluded;
            unset($outcome['rows'], $stackedRows);
            $buildPerformance['stages'][$outcomeLearner->trainingStage()] = $this->elapsedMs($stageStarted);
            // The production learner currently performs its final holdout inside the same bounded pass.
            // Retain the historical stage key for operational/report compatibility.
            $buildPerformance['stages']['holdout_ms'] = 0;

            $stageStarted = hrtime(true);
            $humanOutcome = ['bundle' => [
                'version' => HumanGuidance::VERSION,
                'status' => 'outcome_horizon_unavailable',
                'influence' => false,
                'samples' => 0,
            ]];
            if ($manifest['outcome_available'] ?? true) {
                try {
                    $humanOutcome = $this->humanOutcome->train(
                        $manifest, $settings, TrainingRuntime::algorithmDeadline($this->informationalDeadline($deadline))
                    );
                } catch (Throwable $error) {
                    TrainingRuntime::heartbeat(true);
                    app(ActionLog::class)->write('intelligence.human_outcome.failed', [
                        'reason' => $error::class, 'outcome' => 'skipped',
                    ]);
                    $humanOutcome['bundle']['status'] = 'optional_outcome_training_error';
                }
            }
            $buildPerformance['stages']['human_guidance_ms'] = $this->elapsedMs($stageStarted);

            // Optional CoinGecko evidence is trained independently. Do not let
            // missing/stale context or forest errors suppress Core publication.
            $insightStarted = hrtime(true);
            $insightDeadline = TrainingRuntime::algorithmDeadline($this->informationalDeadline($deadline));
            try {
                $contextRows = $rows->map(function (array $row) use ($datasetRows, $insightDeadline): array {
                    $this->checkDeadline($insightDeadline, 'Optional context preparation');
                    $source = $datasetRows->at($row['_dataset_position']);
                    $row['context_features'] = $source['context_features'] ?? [];
                    $row['context_snapshot_id'] = $source['source']['context_snapshot_id'] ?? null;

                    return $row;
                });
                $coingeckoInsight = $this->coinGeckoInsight->train($contextRows, $manifest['schema'], $insightDeadline);
            } catch (Throwable $error) {
                app(ActionLog::class)->write('coingecko.insight.failed', [
                    'reason' => $error::class, 'outcome' => 'skipped',
                ]);
                $coingeckoInsight = ['bundle' => [
                    'version' => CoinGeckoInsight::VERSION, 'optional' => true,
                    'status' => 'optional_training_error', 'influence' => false,
                    'input_keys' => [], 'snapshots' => 0,
                ]];
            } finally {
                unset($contextRows, $datasetRows);
            }
            TrainingRuntime::heartbeat(true);
            $buildPerformance['stages']['coingecko_insight_ms'] = $this->elapsedMs($insightStarted);

            $outcomeAlgorithmicReady = $outcomeLearner->ready($outcome);
            $actionAlgorithmicReady = $actionLearner->ready($action);
            $outcomeHumanReady = (bool) ($humanOutcome['bundle']['influence'] ?? false);
            $actionHumanReady = (bool) ($humanAction['bundle']['influence'] ?? false);

            $outcomeReady = $outcomeAlgorithmicReady || $outcomeHumanReady;
            $actionReady = $actionAlgorithmicReady || $actionHumanReady;
            $ready = $actionReady;

            $finalizationDeadline = TrainingRuntime::algorithmDeadline($deadline);
            $availableAt = 0;
            foreach ($this->checkedRows($rows, $finalizationDeadline, 'Intelligence model finalization') as $row) {
                $availableAt = max($availableAt, $row['label_available_at_ms'], $row['action_label_available_at_ms'] ?? 0);
            }
            foreach ([$humanOutcome['bundle'], $humanAction['bundle']] as $humanBundle) {
                if (($humanBundle['influence'] ?? false) && isset($humanBundle['available_at_ms'])) {
                    $availableAt = max($availableAt, (int) $humanBundle['available_at_ms']);
                }
            }

            foreach ($patternTreeSpools as &$spilledForest) {
                $this->checkDeadline($finalizationDeadline, 'Intelligence model finalization');
                $spilledForest['estimator']->restoreTrees($spilledForest['spools']);
                $spilledForest['spools'] = [];
                $this->checkDeadline($finalizationDeadline, 'Intelligence model finalization');
            }
            unset($spilledForest);

            $knowledgeRows = count($rows);
            $payload = $this->algorithm->artifactPayload($rows, $finalizationDeadline);
            unset($rows);

            $artifact = [
                'validation_version' => self::VERSION,
                'decision_policy' => SignalDecisionMatrix::VERSION,
                'training_implementation' => TrainingImplementation::metadata($selectedTargets->configurationIdentity),
                'generation_key' => $generation,
                'dataset_id' => $dataset,
                'exchange' => $manifest['exchange'],
                'symbol' => $manifest['symbol'],
                'period' => $manifest['period'],
                'feature_version' => FeatureEngine::VERSION,
                'normalization' => NormalizedVector::VERSION,
                'keys' => $manifest['keys'],
                'pattern_keys' => $patternKeys,
                'patterns' => $patternBundle,
                'coingecko_insight' => [
                    ...$coingeckoInsight['bundle'],
                    'role' => 'informational',
                    'influence' => false,
                    'estimator' => $coingeckoInsight['estimator'] ?? null,
                ],
                'lead_lag' => $leadLagBundle,
                'lead_lag_keys' => $leadLagBundle['keys'],
                'outcome' => [
                    'role' => 'informational',
                    'status' => $outcomeReady ? 'ready' : 'abstaining',
                    'reason' => $outcomeReady ? 'validated' : $outcome['reason'],
                    'algorithmic' => $selectedTargets->describeTraining('outcome', [...$outcome,
                        'training_ms' => $buildPerformance['stages'][$outcomeLearner->trainingStage()],
                    ], $manifest),
                    'human' => $humanOutcome['bundle'],
                    'schema' => $manifest['schema'],
                    'schema_selection' => $schemaSelection ?: [
                        'requested_schema' => $manifest['schema'],
                        'effective_schema' => $manifest['schema'],
                        'fallback_policy' => 'none',
                        'reason' => 'frozen_dataset',
                    ],
                    'validation_target' => 'five_class_forward_outcome',
                    'pattern_ablation' => $patternAblation,
                    'history_status' => ($outcome['selection']['folds'] ?? []) === [] ? 'insufficient_tuning_history' : 'tuning_evaluated',
                    'holdout_from_ms' => $outcome['holdout_from_ms'] ?? null,
                    'holdout_training_labels_available_by_ms' => $outcome['holdout_training_labels_available_by_ms'] ?? null,
                ],
                'action' => [
                    'role' => 'decision',
                    'schema' => $manifest['schema'],
                    'status' => $actionReady ? 'ready' : 'abstaining',
                    'reason' => $actionReady ? 'validated' : $action['reason'],
                    'algorithmic' => $selectedTargets->describeTraining('action', [...$action,
                        'training_ms' => $buildPerformance['stages'][$actionLearner->trainingStage()],
                    ], $manifest),
                    'human' => $humanAction['bundle'],
                    'validation_target' => 'buy_hold_sell_action_labels',
                    'holdout_from_ms' => $action['holdout_from_ms'] ?? null,
                    'holdout_training_labels_available_by_ms' => $action['holdout_training_labels_available_by_ms'] ?? null,
                ],
                // Retain these bundle keys for private artifact persistence compatibility.
                'human_guidance' => $humanOutcome['bundle'],
                'human_keys' => [],
                'candle_guidance' => $humanAction['bundle'],
                'candle_keys' => [],
                'label_definition' => $manifest['label_definition'],
                'outcome_available' => $manifest['outcome_available'] ?? true,
                'action_label_analysis' => $manifest['action_label_analysis'] ?? null,
                'trained_as_of_ms' => $manifest['as_of_ms'],
                'available_at_ms' => $availableAt,
                'source_rows_sha256' => $manifest['rows_sha256'],
                'status' => $ready ? 'ready' : 'abstaining',
                'reason' => $ready ? 'validated' : $actionLearner->unavailableReason(),
                'settings' => $settings,
                'pattern_settings' => $patternSettings,
                'training_data' => [
                    'window' => $window,
                    'snapshot_rows' => $snapshotRows,
                    'age_excluded_rows' => $ageExcluded,
                    'deduplication' => $rowAudit,
                    'schema' => $manifest['schema'],
                    'source_rows' => $sourceRows,
                    'usable_rows' => $knowledgeRows,
                    'action_rows' => $action['samples'],
                    'lead_lag_excluded_rows' => $leadLagExcluded,
                    'skipped' => $manifest['skipped'] ?? [],
                    'reconstruction' => $manifest['reconstruction'] ?? [],
                    'outcome_tuning_rows' => $outcome['training_rows'],
                    'outcome_holdout_rows' => $outcome['holdout_rows'],
                    'action_tuning_rows' => $action['training_rows'],
                    'action_holdout_rows' => $action['holdout_rows'],
                ],
                ...$outcomeLearner->legacyMetadata($outcome),
                ...$actionLearner->legacyMetadata($action),
                ...$payload,
                'build_performance' => $buildPerformance,
            ];

            $publicationGuard = function () use ($finalizationDeadline, $deadline, $lock, $beforePublish): void {
                TrainingRuntime::heartbeat(true);
                if (! $lock->isOwnedByCurrentProcess()) {
                    throw new RuntimeException('Intelligence training lock ownership was lost before publication.');
                }
                $this->checkDeadline($finalizationDeadline, 'Intelligence model finalization');
                if (microtime(true) > $deadline) {
                    throw new RuntimeException('Intelligence build exceeded its aggregate job timeout before publication.');
                }
                $beforePublish?->__invoke();
            };
            $publicationGuard();

            return $this->models->save($artifact, beforeCommit: $publicationGuard);
        } finally {
            if (isset($patternTreeSpools)) {
                foreach ($patternTreeSpools as $spilledForest) {
                    $spilledForest['estimator']->closeSpools($spilledForest['spools']);
                }
            }
            TrainingRuntime::unregisterLock($lock);
            $lock->release();
        }
    }

    /** @return Generator<int, array<string, mixed>> */
    private function projectRows(iterable $datasetRows, array $manifest, int $fromMs, int &$ageExcluded,
        float $deadline): Generator
    {
        foreach ($datasetRows as $position => $row) {
            $this->checkDeadline($deadline, 'Intelligence row preparation');
            if ($row['decision_at_ms'] < $fromMs) {
                $ageExcluded++;

                continue;
            }
            $outcomeLabel = $row['label'] ?? null;
            $actionLabel = $row['action_label'] ?? null;
            $actionAvailableAt = $row['action_label_available_at_ms'] ?? $row['label_available_at_ms'];
            if (! isset($row['patterns'])
                || $row['label_available_at_ms'] > $manifest['as_of_ms']
                || ($outcomeLabel !== null && ! in_array($outcomeLabel, SemanticLabels::OUTCOMES, true))
                || ($actionLabel !== null && (! in_array($actionLabel, ['buy', 'hodl', 'sell'], true)
                    || ! is_int($actionAvailableAt) || $actionAvailableAt <= $row['decision_at_ms']
                    || $actionAvailableAt > $manifest['as_of_ms']))
                || ($outcomeLabel === null && $actionLabel === null)) {
                throw new InvalidArgumentException('Invalid Outcome/Action knowledge row.');
            }
            foreach ($row['patterns'] as $pattern) {
                if (! in_array($pattern['type'] ?? null, PatternCatalog::TYPES, true)
                    || ! in_array($pattern['label'] ?? null, ['completed', 'failed'], true)
                    || ! is_int($pattern['label_available_at_ms'] ?? null)
                    || $pattern['label_available_at_ms'] <= $row['decision_at_ms']
                    || $pattern['label_available_at_ms'] > $row['label_available_at_ms']) {
                    throw new InvalidArgumentException('Pattern outcome is outside the closed Outcome horizon.');
                }
            }
            yield [
                'decision_at_ms' => $row['decision_at_ms'],
                'label_available_at_ms' => $row['label_available_at_ms'],
                'vector' => NormalizedVector::from($row['vector'], $manifest['keys']),
                'label' => $outcomeLabel,
                'action_label' => $actionLabel,
                'action_label_available_at_ms' => $row['action_label_available_at_ms'] ?? null,
                '_dataset_position' => $position,
            ];
        }
    }

    /**
     * @param  iterable<array<string, mixed>>  $rows
     * @return Generator<int, array<string, mixed>>
     */
    private function checkedRows(iterable $rows, float $deadline, string $stage): Generator
    {
        foreach ($rows as $row) {
            $this->checkDeadline($deadline, $stage);
            yield $row;
        }
        $this->checkDeadline($deadline, $stage);
    }

    /**
     * Enrich one record at a time and release the original temporary row store.
     * DatasetStore guarantees strictly increasing decision timestamps, so
     * all pre-validation rows form a prefix of the array.
     */
    private function applyLeadLag(TrainingRows &$rows, array $bundle, array $series, float $deadline): int
    {
        if ($bundle['keys'] === []) {
            return 0;
        }

        $excluded = 0;
        $count = count($rows);
        while ($excluded < $count && $rows[$excluded]['decision_at_ms'] <= $bundle['available_at_ms']) {
            $this->checkDeadline($deadline, 'Intelligence feature preparation');
            $excluded++;
        }
        $sourceRows = $rows->slice($excluded);
        $rows = TrainingRows::from((function () use ($sourceRows, $bundle, $series, $deadline): Generator {
            foreach ($this->checkedRows($sourceRows, $deadline, 'Intelligence feature preparation') as $row) {
                $evidence = $this->leadLag->features($bundle, $series, $row['decision_at_ms']);
                $row['feature_weights'] = array_fill(0, count($row['vector']), 1.0);
                foreach ($evidence['weights'] as $weight) {
                    $row['feature_weights'][] = $weight;
                }
                foreach ($evidence['vector'] as $value) {
                    $row['vector'][] = $value;
                }
                yield $row;
            }
        })());

        return $excluded;
    }

    private function elapsedMs(int $startedNs): int
    {
        return (int) round((hrtime(true) - $startedNs) / 1_000_000);
    }

    private function informationalDeadline(float $deadline): float
    {
        return $deadline - max(1.0, (float) config('human_training.publication_reserve_seconds', 10));
    }

    private function unavailableOutcome(string $reason): array
    {
        return [
            'selection' => ['k' => null, 'folds' => [], 'candidates' => []],
            'holdout' => ['eligible' => false, 'reason' => $reason],
            'reason' => $reason, 'training_rows' => 0, 'holdout_rows' => 0, 'samples' => 0,
            'holdout_from_ms' => null, 'holdout_training_labels_available_by_ms' => 0,
        ];
    }

    private function checkDeadline(float $deadline, string $stage): void
    {
        TrainingRuntime::heartbeat();
        if (microtime(true) > $deadline) {
            throw new RuntimeException($stage.' time budget exceeded.');
        }
    }
}
