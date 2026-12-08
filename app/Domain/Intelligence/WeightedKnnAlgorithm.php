<?php

namespace App\Domain\Intelligence;

use App\Domain\Research\FeatureSchema;
use App\Domain\Research\SemanticLabels;
use Generator;
use RuntimeException;

/** Existing production KNN policy, kept separate from market orchestration. */
final class WeightedKnnAlgorithm implements ProductionAlgorithm
{
    public const ID = 'weighted_knn';

    public function __construct(
        private AutomaticPatternAblation $patternAblation,
        private ModelStore $models,
    ) {}

    public function settings(): array
    {
        $settings = config('intelligence.knn');
        $settings['outcome'] = config('intelligence.outcome');

        return $settings;
    }

    public function schemaMetadata(string $schema): array
    {
        return ['knn_schema' => FeatureSchema::baseSchema($schema), 'context_in_knn' => false];
    }

    public function schemaFallbackVersion(): string
    {
        return KnnSchemaFallback::VERSION;
    }

    public function inspectSchema(string $exchange, string $symbol, string $period, int $from, int $to, int $asOf, int $horizon, float $deadline): array
    {
        return app(KnnSchemaFallback::class)->inspect($exchange, $symbol, $period, $from, $to, $asOf, $horizon, $deadline);
    }

    private function learner(array $settings): WeightedKnn
    {
        return new WeightedKnn(
            $settings['max_distance'], $settings['min_effective_neighbors'], $settings['min_confidence']
        );
    }

    public function validateRows(iterable $rows, array $settings): void
    {
        $this->learner($settings)->validatePreparedRows($rows);
    }

    public function ready(array $training): bool
    {
        return $training['selection']['k'] !== null && ($training['holdout']['eligible'] ?? false);
    }

    public function report(string $target, array $training, array $settings): array
    {
        $report = [
            'algorithm' => self::ID,
            'status' => $this->ready($training) ? 'ready' : 'abstaining',
            'reason' => $training['reason'],
            'k' => $training['selection']['k'],
            'selection' => $training['selection'],
            'holdout' => $training['holdout'],
        ];
        if ($target === 'action') {
            $report['samples'] = $training['samples'];
            $report['validation_basis'] = $training['validation_basis'] ?? 'finalized_historical_action_labels';
        }

        $report['diagnostics'] = KnnDiagnostics::training($target, $report, $settings, statistics: [
            'training_rows' => $training['training_rows'] ?? null,
            'holdout_rows' => $training['holdout_rows'] ?? null,
            'training_ms' => $training['training_ms'] ?? null,
        ]);

        return $report;
    }

    public function unavailableReason(string $target): string
    {
        return $target.'_knn_unavailable';
    }

    /** Preserve the private format and existing report/Client compatibility keys. */
    public function artifactMetadata(array $outcome, array $action): array
    {
        return [
            'knn_schema_version' => FeatureSchema::VERSION,
            'knn_engine' => 'rubix-ml-3.1-weighted',
            'k' => $outcome['selection']['k'],
            'action_k' => $action['selection']['k'],
            'selection' => $outcome['selection'],
            'holdout' => $outcome['holdout'],
            'holdout_from_ms' => $outcome['holdout_from_ms'],
            'holdout_training_labels_available_by_ms' => $outcome['holdout_training_labels_available_by_ms'],
            'action_selection' => $action['selection'],
            'action_holdout' => $action['holdout'],
        ];
    }

    public function artifactPayload(TrainingRows $rows, float $deadline): array
    {
        return ['knowledge_rows' => count($rows), 'knowledge' => $this->projectKnowledgeRows($rows, $deadline)];
    }

    /** @return Generator<int, array<string, mixed>> */
    private function projectKnowledgeRows(TrainingRows $rows, float $deadline): Generator
    {
        foreach ($rows as $row) {
            $this->checkDeadline($deadline, 'Intelligence model finalization');
            yield [
                'decision_at_ms' => $row['decision_at_ms'],
                'label_available_at_ms' => $row['label_available_at_ms'],
                'vector' => $row['vector'],
                'label' => $row['label'],
                'action_label' => $row['action_label'],
                'action_label_available_at_ms' => $row['action_label_available_at_ms'] ?? null,
                'feature_weights' => $row['feature_weights'] ?? [],
            ];
        }
        $this->checkDeadline($deadline, 'Intelligence model finalization');
    }

    public function trainingStage(string $target): string
    {
        return $target === 'outcome' ? 'knn_tuning_ms' : 'action_knn_ms';
    }

    public function minimumRows(array $settings, int $horizon, bool $fullFold = false): int
    {
        return TrainingRequirements::minimumRows($settings, $horizon, $fullFold);
    }

    /** Pure calculation: configuration loading must not resolve a container service. */
    public static function runCounts(array $intelligence): array
    {
        $knn = $intelligence['knn'] ?? [];
        $minimumK = max(1, (int) floor((float) ($knn['min_effective_neighbors'] ?? 3)) + 1);
        $maximumK = min((int) ($knn['k_cap'] ?? 65), (int) ($knn['min_train_size'] ?? 250));
        $candidates = max(0, $maximumK - $minimumK + 1);

        return [
            'outcome_candidates' => $candidates,
            'outcome_holdout' => 1,
            'outcome_ablation' => 2,
            'action_candidates' => $candidates,
            'action_holdout' => 1,
        ];
    }

    public function predictOutcome(array $model, array $prepared, int $inferenceAt): array
    {
        $preparedError = $prepared['error'] ?? null;
        $settings = $model['settings'];
        $neighborKnn = $this->learner($settings);
        $outcomeAlgorithmic = OutcomeKnn::abstain(
            $preparedError ?? ($model['outcome']['algorithmic']['reason'] ?? 'outcome_model_unavailable')
        );
        $outcomeK = $model['outcome']['algorithmic']['k'] ?? null;
        if ($preparedError === null && ($model['outcome']['algorithmic']['status'] ?? null) === 'ready'
            && is_int($outcomeK) && $outcomeK > 0) {
            $neighbors = $neighborKnn->neighborsIterable(
                $this->models->knowledge($model), $prepared['vector'], $outcomeK,
                $inferenceAt, $prepared['weights']
            );
            $outcomeAlgorithmic = (new OutcomeKnn($settings))->vote($neighbors, $outcomeK);
        }

        return $outcomeAlgorithmic;
    }

    public function predictAction(array $model, array $prepared, int $inferenceAt): array
    {
        $preparedError = $prepared['error'] ?? null;
        $neighborKnn = $this->learner($model['settings']);
        $actionAlgorithmic = WeightedKnn::abstain(
            $preparedError ?? ($model['action']['algorithmic']['reason'] ?? 'action_model_unavailable')
        );
        $actionK = $model['action']['algorithmic']['k'] ?? null;
        if ($preparedError === null && ($model['action']['algorithmic']['status'] ?? null) === 'ready'
            && is_int($actionK) && $actionK > 0) {
            $actionAlgorithmic = $neighborKnn->predictIterable(
                $this->actionKnowledge($this->models->knowledge($model)), $prepared['vector'], $actionK,
                $inferenceAt, $prepared['weights']
            );
        }

        return $actionAlgorithmic;
    }

    /** Legacy aliases remain stable while newer clients learn algorithm-specific metadata. */
    public function signalMetadata(array $model, array $outcome, array $action): array
    {
        return [
            'outcome_knn' => $outcome,
            'action_knn' => $action,
            'k' => $model['outcome']['algorithmic']['k'] ?? null,
            'action_k' => $model['action']['algorithmic']['k'] ?? null,
            'algorithm_diagnostics' => [
                'outcome' => KnnDiagnostics::prediction($model, 'outcome', $outcome['sources']['components']['algorithmic'] ?? []),
                'action' => KnnDiagnostics::prediction($model, 'action', $action['sources']['components']['algorithmic'] ?? []),
            ],
        ];
    }

    public function readinessDiagnostics(array $report, array $settings, array $outcomeSettings): array
    {
        $data = ['tuning' => null, 'holdout' => null];
        $candidates = $report['selection']['candidates'] ?? [];
        // Action accounting also has a `supported` count. Only the
        // five-class Outcome report has macro-F1 and its Outcome gates.
        $gatesFor = fn (array $metrics): array => array_key_exists('macro_f1', $metrics)
            ? TrainingRequirements::outcomeGates($metrics, $settings, $outcomeSettings)
            : TrainingRequirements::gates($metrics, $settings);
        usort($candidates, function (array $a, array $b) use ($gatesFor): int {
            $passed = fn (array $candidate): int => count(array_filter($gatesFor($candidate), fn (array $gate): bool => $gate['passed']));

            return [$passed($b), $b['semantic_precision'], -$b['k']] <=> [$passed($a), $a['semantic_precision'], -$a['k']];
        });
        $selected = array_values(array_filter($candidates, fn (array $candidate): bool => $candidate['k'] === $report['k']));
        $candidate = $selected[0] ?? $candidates[0] ?? null;
        if ($candidate !== null) {
            $data['tuning'] = ['k' => $candidate['k'], 'gates' => $gatesFor($candidate)];
        }
        $holdout = $report['outcome']['algorithmic']['holdout'] ?? $report['holdout'] ?? null;
        if (($holdout['evaluated'] ?? 0) > 0) {
            $data['holdout'] = $gatesFor($holdout);
        }

        return $data;
    }

    public function trainOutcome(TrainingRows $technicalRows, ?TrainingRows $stackedRows, array $candidatePatternKeys,
        ?int $patternKnownAt, array $settings, float $deadline): array
    {
        $knn = $this->learner($settings);
        $preparationDeadline = TrainingRuntime::algorithmDeadline($deadline);
        $technicalRows = $technicalRows->filter(
            fn (array $row): bool => in_array($row['label'] ?? null, SemanticLabels::OUTCOMES, true)
        );
        if ($stackedRows !== null) {
            $stackedRows = $stackedRows->filter(
                fn (array $row): bool => in_array($row['label'] ?? null, SemanticLabels::OUTCOMES, true)
            );
        }
        [$baseTraining, $baseTest, $cutoff] = $this->splitRows($technicalRows);
        $this->checkDeadline($preparationDeadline, 'Outcome row preparation');
        $defaultAblation = [
            'version' => AutomaticPatternAblation::VERSION,
            'selection_basis' => 'same_k_same_walk_forward_rows_final_holdout_untouched',
            'selected' => 'technical_only',
            'reason' => $candidatePatternKeys === [] ? 'no_validated_pattern_features' : 'no_comparison_k',
            'candidate_pattern_keys' => $candidatePatternKeys,
            'common_rows' => 0,
        ];
        if (count($baseTest) === 0 || count($baseTraining) < $settings['min_train_size']) {
            return $this->emptyTraining('insufficient_outcome_history', count($baseTraining), count($baseTest))
                + ['rows' => $technicalRows, 'pattern_keys' => [], 'pattern_ablation' => $defaultAblation];
        }

        $tuner = new OutcomeKnnTuner($knn, new OutcomeKnn($settings));
        $selection = $tuner->tunePrepared($baseTraining, $settings, $deadline,
            candidateSeconds: TrainingRuntime::algorithmSeconds());
        $rows = $technicalRows;
        $training = $baseTraining;
        $test = $baseTest;
        $patternKeys = [];
        $patternAblation = $defaultAblation;

        $comparison = $this->patternAblation->comparisonCandidate($selection);
        if ($stackedRows !== null && count($stackedRows) > 0 && $comparison !== null && $patternKnownAt !== null) {
            $comparisonK = $comparison['k'];
            $commonBaseTraining = $baseTraining->filter(
                fn (array $row): bool => $row['decision_at_ms'] > $patternKnownAt
            );
            $stackedTraining = $stackedRows->filter(
                fn (array $row): bool => $row['decision_at_ms'] < $cutoff
                    && $row['label_available_at_ms'] < $cutoff
            );

            if (count($commonBaseTraining) >= $settings['min_train_size']
                && count($stackedTraining) === count($commonBaseTraining)) {
                $technicalComparison = $tuner->evaluateWalkForwardPrepared(
                    $commonBaseTraining, $settings, $comparisonK, TrainingRuntime::algorithmDeadline($deadline)
                );
                $stackedComparison = $tuner->evaluateWalkForwardPrepared(
                    $stackedTraining, $settings, $comparisonK, TrainingRuntime::algorithmDeadline($deadline)
                );
                $patternAblation = $this->patternAblation->chooseAtK(
                    $technicalComparison['report'], $stackedComparison['report'],
                    $candidatePatternKeys, count($commonBaseTraining)
                );
                $patternAblation['common_tuning_rows'] = count($commonBaseTraining);

                if ($patternAblation['selected'] === 'technical_plus_patterns') {
                    $patternKeys = $candidatePatternKeys;
                    $rows = $stackedRows;
                    $training = $stackedTraining;
                    $test = $stackedRows->filter(
                        fn (array $row): bool => $row['decision_at_ms'] >= $cutoff
                    );
                    $selection = $this->replaceSelectionCandidate(
                        $selection, $stackedComparison['report'], $stackedComparison['folds'], $comparisonK
                    );
                }
            } else {
                $patternAblation['reason'] = 'insufficient_common_chronological_rows';
                $patternAblation['common_rows'] = min(count($commonBaseTraining), count($stackedTraining));
            }
        }

        $holdout = $selection['k'] === null || count($test) === 0
            ? ['eligible' => false, 'reason' => 'no_eligible_k']
            : $tuner->evaluatePrepared($training, $test, $selection['k'], $settings,
                TrainingRuntime::algorithmDeadline($deadline));
        $reason = $selection['k'] === null ? 'no_eligible_k'
            : (($holdout['eligible'] ?? false) ? 'validated' : 'holdout_failed');

        return compact('selection', 'holdout', 'reason')
            + [
                'training_rows' => count($training),
                'holdout_rows' => count($test),
                'samples' => count($rows),
                'holdout_from_ms' => $cutoff,
                'holdout_training_labels_available_by_ms' => $training->max('label_available_at_ms'),
                'rows' => $rows,
                'pattern_keys' => $patternKeys,
                'pattern_ablation' => $patternAblation,
            ];
    }

    public function trainAction(TrainingRows $rows, array $settings, float $deadline): array
    {
        $knn = $this->learner($settings);
        $preparationDeadline = TrainingRuntime::algorithmDeadline($deadline);
        $actionRows = $rows->filter(static function (array $row): bool {
            if (! in_array($row['action_label'] ?? null, ['buy', 'hodl', 'sell'], true)) {
                return false;
            }
            // Historical reference labels must already be finalized. In real snapshots
            // Action labels have their own availability time; older fixture datasets
            // may carry only the common label_available_at_ms timestamp.
            $available = $row['action_label_available_at_ms'] ?? $row['label_available_at_ms'] ?? null;

            return is_int($available) && $available > $row['decision_at_ms'];
        })->map(static function (array $row): array {
            $label = $row['action_label'];
            $row['label'] = $label;
            $row['label_available_at_ms'] = $row['action_label_available_at_ms'] ?? $row['label_available_at_ms'];
            $row['semantic_bottom'] = $label === 'buy';
            $row['semantic_top'] = $label === 'sell';

            return $row;
        });
        $count = count($actionRows);
        $this->checkDeadline($preparationDeadline, 'Action row preparation');
        if ($count < $settings['min_train_size'] + $settings['test_size']) {
            return $this->emptyTraining('insufficient_action_history', 0, 0, $count);
        }

        $testStart = (int) floor($count * 0.8);
        $test = $actionRows->slice($testStart);
        $cutoff = $test[0]['decision_at_ms'];
        $training = $actionRows->slice(0, $testStart)->filter(
            fn (array $row): bool => $row['label_available_at_ms'] < $cutoff
        );
        unset($actionRows);
        $this->checkDeadline($preparationDeadline, 'Action row preparation');
        if (count($training) < $settings['min_train_size']) {
            return $this->emptyTraining('insufficient_action_history', count($training), count($test), $count);
        }

        $tuner = new KnnTuner($knn);
        $selection = $tuner->tunePrepared($training, $settings, $deadline,
            candidateSeconds: TrainingRuntime::algorithmSeconds());
        $holdout = $selection['k'] === null
            ? ['eligible' => false, 'reason' => 'no_eligible_k']
            : $tuner->evaluatePrepared($training, $test, $selection['k'], $settings,
                TrainingRuntime::algorithmDeadline($deadline));
        $reason = $selection['k'] === null ? ($selection['reason'] ?? 'no_eligible_k')
            : match ($holdout['validation_status']) {
                'validated' => 'validated',
                'insufficient_evidence' => 'insufficient_directional_evidence',
                default => 'holdout_failed',
            };

        return compact('selection', 'holdout', 'reason')
            + ['training_rows' => count($training), 'holdout_rows' => count($test), 'samples' => $count,
                'validation_basis' => 'finalized_historical_action_labels'];
    }

    private function emptyTraining(string $reason, int $trainingRows = 0, int $holdoutRows = 0, int $samples = 0): array
    {
        return [
            'selection' => ['k' => null, 'folds' => [], 'candidates' => []],
            'holdout' => ['eligible' => false, 'reason' => $reason],
            'reason' => $reason,
            'training_rows' => $trainingRows,
            'holdout_rows' => $holdoutRows,
            'samples' => $samples,
            'holdout_from_ms' => null,
            'holdout_training_labels_available_by_ms' => 0,
        ];
    }

    private function splitRows(TrainingRows $rows): array
    {
        $testStart = (int) floor(count($rows) * 0.8);
        $test = $rows->slice($testStart);
        $cutoff = $test[0]['decision_at_ms'] ?? 0;
        $training = $rows->slice(0, $testStart)->filter(
            fn (array $row): bool => $row['label_available_at_ms'] < $cutoff
        );

        return [$training, $test, $cutoff];
    }

    private function replaceSelectionCandidate(array $selection, array $candidate, array $folds, int $k): array
    {
        $replaced = false;
        foreach ($selection['candidates'] as &$existing) {
            if (($existing['k'] ?? null) === $k) {
                $existing = $candidate;
                $replaced = true;
                break;
            }
        }
        unset($existing);
        if (! $replaced) {
            $selection['candidates'][] = $candidate;
            usort($selection['candidates'], fn (array $a, array $b): int => $a['k'] <=> $b['k']);
        }
        $selection['k'] = $k;
        $selection['folds'] = $folds;
        $selection['selection'] = 'pattern_ablation_same_k_then_holdout';

        return $selection;
    }

    private function actionKnowledge(iterable $rows): iterable
    {
        foreach ($rows as $row) {
            if (! in_array($row['action_label'] ?? null, ['buy', 'hodl', 'sell'], true)) {
                continue;
            }
            $row['label'] = $row['action_label'];
            yield $row;
        }
    }

    private function checkDeadline(float $deadline, string $stage): void
    {
        TrainingRuntime::heartbeat();
        if (microtime(true) > $deadline) {
            throw new RuntimeException($stage.' time budget exceeded.');
        }
    }
}
