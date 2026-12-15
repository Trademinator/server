<?php

namespace App\Domain\Intelligence;

use Illuminate\Support\Str;
use RuntimeException;

/** Only an authorized per-market Action policy can use a retained fitted learner. */
final class WeeklyAction implements ProductionTargetAlgorithm
{
    public const POLICY = 'qualified-action-v1';

    private function __construct(private readonly array $contract) {}

    public static function supports(string $name): bool
    {
        return in_array($name, ['weighted_knn', 'decision_tree', 'random_forest', 'neural_network'], true);
    }

    public static function approved(array $provenance): bool
    {
        $c = $provenance['contract'] ?? [];

        return ($provenance['policy'] ?? null) === self::POLICY && self::supports($c['algorithm'] ?? '')
            && $c['algorithm'] === ($provenance['algorithm'] ?? null)
            && Str::isUuid($c['session'] ?? '') && Str::isUuid($c['run'] ?? '')
            && preg_match('/^[a-f0-9]{64}$/D', $c['variant'] ?? '') === 1
            && preg_match('/^[a-f0-9]{64}$/D', $c['schema_hash'] ?? '') === 1
            && preg_match('/^[a-f0-9]{64}$/D', $c['runtime'] ?? '') === 1
            && preg_match('/^[a-f0-9]{64}$/D', $c['label_profile'] ?? '') === 1
            && preg_match('/^[a-f0-9]{64}$/D', $c['execution'] ?? '') === 1
            && ($c['decision_policy'] ?? null) === SignalDecisionMatrix::VERSION
            && ($c['minimum'] ?? null) === ResearchAlgorithmParameters::MINIMUM_PREDICTION_PROBABILITY
            && preg_match('/^[a-f0-9]{64}$/D', $provenance['fit_sha256'] ?? '') === 1;
    }

    /** H is a measured Outcome horizon. The versioned Action rule and its inputs must stay fixed. */
    public static function labelContract(array $definition): array
    {
        if (($definition['horizon_source'] ?? null) === 'action_pivot_frequency_weighted_mean') {
            unset($definition['horizon']);
        }

        return $definition;
    }

    private static function schemaHash(array $model): string
    {
        return ComparisonDigest::hash([
            $model['exchange'], $model['symbol'], $model['period'], $model['keys'], $model['feature_version'],
            $model['normalization'], AlgorithmicLabelSets::ACTION_VERSION, self::labelContract($model['label_definition']),
            array_intersect_key($model['action_label_analysis'], array_flip(['taker_fee', 'history_policy', 'formula'])),
        ]);
    }

    public static function restore(array $model): self
    {
        $provenance = $model['action']['algorithmic']['provenance'];
        if (! self::approved($provenance)) {
            throw new \InvalidArgumentException('Missing weekly Action authorization.');
        }

        return new self($provenance['contract']);
    }

    public static function activate(array $model, array $session, array $encoded, array $holdout): array
    {
        $m = $session['manifest'];
        $learner = new self([
            'algorithm' => $m['algorithm'], 'session' => $session['session_id'], 'run' => $m['run_id'],
            'variant' => $m['variant_id'], 'minimum' => $m['minimum_probability'],
            'decision_policy' => $m['decision_policy'], 'schema_hash' => self::schemaHash($model),
            'runtime' => ComparisonDigest::hash($m['runtime']),
            'execution' => ComparisonDigest::hash($m['paper']),
            'label_profile' => $m['label_profile'],
        ]);
        $fit = $learner->decode($encoded, $m['fit']['sha256']);
        $model['action']['algorithmic'] = [
            ...$learner->report(['fit' => $encoded, 'holdout' => $holdout]),
            'algorithm' => $learner->id(), 'settings' => $learner->settings(),
            'provenance' => [
                'version' => 'production-target-v1', 'target' => 'action', 'algorithm' => $learner->id(),
                'policy' => self::POLICY, 'dataset_id' => $model['dataset_id'],
                'source_rows_sha256' => $model['source_rows_sha256'], 'trained_as_of_ms' => $model['trained_as_of_ms'],
                ...$learner->provenance($encoded),
            ],
        ];
        $model['action']['algorithmic']['provenance']['evaluated_dataset_id'] = $session['dataset_id'];
        $model['action']['algorithmic']['provenance']['evaluated_rows_sha256'] = $session['source_rows_sha256'];
        $model['action']['algorithmic']['provenance']['holdout_from_ms'] = $holdout['from_ms'];
        $model['action']['algorithmic']['provenance']['holdout_training_labels_available_by_ms'] = $fit['trained_until_ms'];
        $model['action']['holdout_from_ms'] = $holdout['from_ms'];
        $model['action']['holdout_training_labels_available_by_ms'] = $fit['trained_until_ms'];
        $model['training_data']['action_rows'] = $fit['training_rows'] + $holdout['evaluated'];
        $model['training_data']['action_tuning_rows'] = $fit['training_rows'];
        $model['training_data']['action_holdout_rows'] = $holdout['evaluated'];
        $model['training_implementation']['action_policy'] = self::POLICY;
        $model['training_implementation']['fingerprint'] = ComparisonDigest::hash([$model['training_implementation']['fingerprint'] ?? null, $learner->contract]);
        $model['generation_key'] = hash('sha256', 'weekly-action|'.$session['session_id']);
        $model['available_at_ms'] = now()->getTimestampMs();
        unset($model['action_k'], $model['action_selection'], $model['action_holdout'], $model['compacted_from_model_id']);

        return [...$model, ...$learner->legacyMetadata(['fit' => $encoded, 'holdout' => $holdout])];
    }

    private function decode(array $encoded, string $sha): array
    {
        if (! hash_equals($sha, $encoded['sha256'] ?? '')) {
            throw new RuntimeException('Weekly Action checksum mismatch.');
        }
        $fit = EvaluatedResearchFit::decode($encoded);
        if ($fit['target'] !== 'action' || $fit['algorithm'] !== $this->id()
            || $fit['variant_id'] !== $this->contract['variant']
            || ComparisonDigest::hash($fit['settings']) !== $this->contract['variant']
            || $fit['minimum_probability'] !== $this->minimumConfidence()
            || ComparisonDigest::hash($fit['runtime']) !== $this->contract['runtime']) {
            throw new RuntimeException('Weekly Action fit is incompatible with the approved policy.');
        }

        return $fit;
    }

    public function verify(array $model): array
    {
        $sha = $model['action']['algorithmic']['provenance']['fit_sha256'];
        if (self::schemaHash($model) !== $this->contract['schema_hash'] || ($model['lead_lag_keys'] ?? []) !== []) {
            throw new RuntimeException('Weekly Action feature contract changed.');
        }

        return $this->decode($model['weekly_action_fit'], $sha);
    }

    public function id(): string
    {
        return $this->contract['algorithm'];
    }

    public function target(): string
    {
        return 'action';
    }

    public function policy(): string
    {
        return self::POLICY;
    }

    public function settings(): array
    {
        return $this->contract;
    }

    public function minimumConfidence(): float
    {
        return (float) $this->contract['minimum'];
    }

    public function validateRows(iterable $rows): void
    {
        foreach ($rows as $row) {
            if (! is_array($row['vector'] ?? null) || ! array_is_list($row['vector'])) {
                throw new RuntimeException('Weekly Action requires normalized feature vectors.');
            }
        }
    }

    /** Refresh only the winning parameter configuration. An invalid refresh leaves the old head alone. */
    public function train(TrainingRows $rows, float $deadline, array $context = []): array
    {
        $source = $context['manifest'];
        // Dataset files contain M2 inputs. TournamentComparison normalizes each vector into M4 space.
        if (($source['normalization'] ?? 'fixed_m2_v1_no_fitting') !== 'fixed_m2_v1_no_fitting'
            || $this->contract['label_profile'] !== app(AlgorithmicLabelSets::class)->profile($source['exchange'], $source['symbol'])
            || $this->contract['schema_hash'] !== self::schemaHash([...$source, 'normalization' => NormalizedVector::VERSION])
            || ComparisonDigest::hash(FairCandidateEvaluator::runtime()) !== $this->contract['runtime']) {
            throw new RuntimeException('Changed Action training contract requires a new qualification.');
        }
        $cohort = app(TournamentComparison::class)->prepare($source['dataset_id'], 2400);
        if ($cohort['normalization'] !== NormalizedVector::VERSION) {
            throw new RuntimeException('Incompatible normalized Action vectors.');
        }
        $task = $cohort['targets']['action'];
        if (($task['legacy_action_times'] ?? 0) !== 0) {
            throw new RuntimeException('Missing explicit Action label maturity.');
        }
        foreach ($cohort['rows'] as $row) {
            foreach ($row['feature_weights'] as $weight) {
                if ((float) $weight !== 1.0) {
                    throw new RuntimeException('Changed Action feature weights require qualification.');
                }
            }
        }
        $fair = app(FairResearchTournament::class);
        $manifest = $fair->manifest(ComparisonDigest::hash($cohort), $cohort, null, 'distributed');
        $variant = $this->contract['variant'];
        $plan = $manifest['candidates']['action'][$this->id()][$variant] ?? throw new RuntimeException('Qualified Action variant changed.');
        $split = $task['holdout'];
        $thresholds = $manifest['thresholds']['action'];
        if (ComparisonDigest::hash(FairShadowPaper::policy($thresholds['balance'], $source['symbol'], '5')) !== $this->contract['execution']) {
            throw new RuntimeException('Changed market execution rules require qualification.');
        }
        $end = hrtime(true) + (int) ((TrainingRuntime::algorithmDeadline($deadline) - microtime(true)) * 1e9);
        $result = $fair->evaluateSplit($cohort['rows'], 'action', $this->id(), $variant, $plan, $split, $thresholds,
            $manifest['runtime'], $end, true, true, true);
        $result['balance'] = TournamentBalanceReplay::run($thresholds['balance'], [$result]);
        if (! FairTournamentRanking::confirm($result, 'action', $thresholds)['holdout_confirmed']) {
            throw new RuntimeException('Qualified Action refresh failed independent holdout validation.');
        }
        $fit = $this->decode($result['fitted_artifact'], $result['fitted_artifact']['sha256']);

        return [
            'fit' => $result['fitted_artifact'], 'holdout' => self::holdout($result, $split),
            'samples' => $fit['training_rows'] + $result['evaluated'], 'training_rows' => $fit['training_rows'],
            'holdout_rows' => $result['evaluated'], 'holdout_from_ms' => $split['test_from_ms'],
            'holdout_training_labels_available_by_ms' => $fit['trained_until_ms'], 'reason' => 'validated',
        ];
    }

    public static function holdout(array $result, array $split): array
    {
        return ['from_ms' => $split['test_from_ms'], 'eligible' => true, 'semantic_precision' => $result['directional_precision'],
            ...array_intersect_key($result, array_flip(['evaluated', 'supported', 'directional_precision', 'macro_f1', 'coverage', 'calibration_error']))];
    }

    public function provenance(array $encoded): array
    {
        return ['contract' => $this->contract, 'fit_sha256' => $encoded['sha256']];
    }

    public function ready(array $training): bool
    {
        return isset($training['fit']) && ($training['holdout']['eligible'] ?? false);
    }

    public function report(array $training): array
    {
        $fit = $this->decode($training['fit'], $training['fit']['sha256']);

        return ['status' => 'ready', 'reason' => 'validated', 'holdout' => $training['holdout'],
            'samples' => $fit['training_rows'], 'parameters' => $fit['parameters'], 'trained_until_ms' => $fit['trained_until_ms'],
            'k' => $fit['state']['k'] ?? null];
    }

    public function unavailableReason(): string
    {
        return 'qualified_action_unavailable';
    }

    public function trainingStage(): string
    {
        return 'action_ms';
    }

    public function minimumRows(int $horizon, bool $fullFold = false): int
    {
        return 25;
    }

    public function predict(array $model, array $prepared, int $inferenceAt): array
    {
        $fit = $this->verify($model);
        if (isset($prepared['error']) || count($prepared['vector'] ?? []) !== count($model['keys'])
            || $inferenceAt <= $fit['trained_until_ms'] || $inferenceAt < $model['available_at_ms']) {
            return SignalAbstention::action($prepared['error'] ?? 'qualified_action_unavailable');
        }
        $input = ['vector' => $prepared['vector'], 'feature_weights' => [], 'decision_at_ms' => $inferenceAt];
        $scores = AlgorithmRegistry::current()->research($this->id(), 'action')
            ->probabilities($fit['state'], [$input], 'action', $fit['settings'])[0];
        $labels = TournamentComparison::TARGETS['action'];
        $decision = FairTournamentMetrics::prediction($labels, $scores, $this->minimumConfidence());
        $votes = array_replace(array_fill_keys($labels, 0.0), $scores);

        return ['action' => $decision['predicted'] ?? 'hodl', 'reason' => $decision['reason'],
            'votes' => $votes, 'confidence' => $decision['confidence'] ?? 0.0, 'similarity' => 1.0,
            'neighbors' => $fit['state']['k'] ?? 0, 'effective_neighbors' => (float) ($fit['state']['k'] ?? 0)];
    }

    public function predictionDiagnostics(array $model, array $prediction): array
    {
        return ['parameters' => $model['action']['algorithmic']['parameters'] ?? [], 'reason' => $prediction['reason'] ?? 'unavailable',
            'qualification_session' => $this->contract['session']];
    }

    public function legacyMetadata(array $training): array
    {
        return ['weekly_action_fit' => $training['fit'], 'action_holdout' => $training['holdout'],
            'action_k' => $this->id() === WeightedKnnAlgorithm::ID ? $this->report($training)['k'] : null];
    }

    public function legacySignal(array $model, array $prediction): array
    {
        return ['action_knn' => $prediction, 'action_k' => $model['action_k'] ?? null];
    }

    public function readinessDiagnostics(array $report, array $outcomeSettings): array
    {
        return [];
    }
}
