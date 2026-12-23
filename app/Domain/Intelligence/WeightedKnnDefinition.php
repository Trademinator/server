<?php

namespace App\Domain\Intelligence;

use InvalidArgumentException;
use RuntimeException;

final class WeightedKnnDefinition implements PreparesInference, ProductionLearnerDefinition, ResearchStateCodec, TunableResearchLearner
{
    public function id(): string
    {
        return WeightedKnnAlgorithm::ID;
    }

    public function label(): string
    {
        return 'Weighted KNN';
    }

    public function targets(): array
    {
        return ['outcome', 'action'];
    }

    public function researchPolicy(): string
    {
        return 'weighted-knn-research-fixed-v1';
    }

    public function shadowFormat(): string
    {
        return 'weighted-knn-shadow-rows-v1';
    }

    public function researchSettings(array $intelligence): array
    {
        return array_replace(['max_distance' => 0.25, 'min_effective_neighbors' => 3.0, 'min_confidence' => 0.6], $intelligence['knn'] ?? []);
    }

    public function searchSettings(array $base): array
    {
        return array_map(static fn (int $k): array => [...$base, 'research_k' => $k], [5, 9, 17]);
    }

    private function researchK(int $rows, array $settings): int
    {
        return min($rows, $settings['research_k'] ?? ResearchAlgorithmParameters::K);
    }

    public function parameters(int $trainingRows, array $settings = []): array
    {
        return [
            ...KnnDiagnostics::parameters($settings, $trainingRows > 0 ? $this->researchK($trainingRows, $settings) : null, 'fixed', false),
            'k' => AlgorithmDiagnostics::parameter('K (neighbors)', 'integer', $trainingRows > 0 ? $this->researchK($trainingRows, $settings) : null,
                'fixed', ['default' => ResearchAlgorithmParameters::K, 'min' => 1]),
        ];
    }

    public function shadowParameters(int $trainingRows): array
    {
        $parameters = $this->parameters($trainingRows);
        unset($parameters['max_distance'], $parameters['min_effective_neighbors'], $parameters['min_confidence']);

        return $parameters;
    }

    public function fit(array $training, string $target, array $settings): array
    {
        return ['estimator' => null, 'training' => $training, 'k' => $this->researchK(count($training), $settings)];
    }

    public function probabilities(array $state, array $batch, string $target, array $settings): array
    {
        return $this->prepareInference($state, $target, $settings)($batch);
    }

    public function exportState(array $state): array
    {
        if (! is_array($state['training'] ?? null) || ! is_int($state['k'] ?? null) || $state['k'] < 1 || ($state['estimator'] ?? null) !== null) {
            throw new RuntimeException('Invalid research KNN rows or neighbour count.');
        }

        return $state;
    }

    public function restoreState(array $payload): array
    {
        $state = $this->exportState($payload);
        (new WeightedKnn)->validatePreparedRows($state['training']);

        return $state;
    }

    public function prepareInference(array $state, string $target, array $settings): \Closure
    {
        $knn = new WeightedKnn((float) $settings['max_distance'], (float) $settings['min_effective_neighbors'], (float) $settings['min_confidence']);
        $training = $state['training'];
        $knn->validatePreparedRows($training);
        $k = (int) $state['k'];
        $voter = $target === 'action' ? $knn : new OutcomeKnn($settings);

        return static function (array $batch) use ($knn, $training, $k, $voter): array {
            $probs = [];
            foreach ($knn->neighborBatchesPrepared($training, $batch, $k) as $entry) {
                $result = $voter->vote($entry['neighbors'], $k);
                $probs[] = $result['reason'] === 'supported' ? $result['votes'] : [];
            }

            return $probs;
        };
    }

    public function statistics(array $state): array
    {
        return [];
    }

    public function shadowPrediction(array $state, array $vector, int $decisionAt, string $target): array
    {
        $result = $this->replayPrediction($state, $vector, $decisionAt, $target);

        return ['probabilities' => $result['votes'] ?? [], 'supported' => ($result['reason'] ?? '') === 'supported',
            'reason' => $result['reason'] ?? 'insufficient_evidence'];
    }

    public function replayPrediction(array $state, array $vector, int $decisionAt, string $target): array
    {
        // Retain the historic shadow policy; production uses frozen settings.
        if (! is_array($state['training'] ?? null) || ! is_int($state['k'] ?? null) || $state['k'] < 1) {
            throw new RuntimeException('Invalid shadow KNN state.');
        }
        $knn = new WeightedKnn;
        $neighbors = $knn->neighbors($state['training'], $vector, $state['k'], $decisionAt);

        return $target === 'action' ? $knn->vote($neighbors, $state['k'])
            : (new OutcomeKnn(config('intelligence.knn')))->vote($neighbors, $state['k']);
    }

    public function productionPolicy(string $target): string
    {
        return $target === 'outcome' ? OutcomeKnnTuner::POLICY_VERSION : KnnTuner::POLICY_VERSION;
    }

    public function productionStorage(): string
    {
        return KnnModelStorage::class;
    }

    public function productionStorageFormat(): string
    {
        return KnnModelStorage::FORMAT_VERSION;
    }

    public function productionValidation(string $target, array $intelligence): array
    {
        $settings = [...($intelligence['knn'] ?? []), 'outcome' => $intelligence['outcome'] ?? []];
        $validation = KnnDiagnostics::training($target, [], $settings)['validation'];

        return array_intersect_key($validation, array_flip(['basis', 'primary_metric', 'thresholds']));
    }

    public function productionParameters(): array
    {
        return KnnDiagnostics::parameters([], null, 'tuned');
    }

    public function productionOverrides(array $settings): array
    {
        if (array_diff(array_keys($settings), ['k_cap', 'max_distance', 'min_effective_neighbors', 'min_confidence']) !== []) {
            throw new InvalidArgumentException('Unsupported learner settings.');
        }
        foreach ($settings as $name => $value) {
            if ($name === 'k_cap') {
                if (! is_int($value) || $value < 1) {
                    throw new InvalidArgumentException('Invalid K search cap.');
                }
            } elseif ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value)
                || match ($name) {
                    'max_distance' => $value <= 0 || $value > 1,
                    'min_effective_neighbors' => $value < 1,
                    'min_confidence' => $value < 0.5 || $value > 1,
                }) {
                throw new InvalidArgumentException('Invalid learner threshold.');
            }
        }
        ksort($settings);

        return $settings;
    }

    public function targetSettings(array $intelligence, array $sharedSettings, array $overrides): array
    {
        $settings = array_replace($sharedSettings, $overrides);
        new WeightedKnn($settings['max_distance'], $settings['min_effective_neighbors'], $settings['min_confidence']);

        return $settings;
    }

    public function productionTarget(string $target, array $settings): ProductionTargetAlgorithm
    {
        return new WeightedKnnTarget(app(ProductionAlgorithm::class), $target, $settings);
    }

    public function productionRuns(string $target, array $intelligence, array $overrides): array
    {
        $knn = array_replace($intelligence['knn'] ?? [], $overrides);
        $minimumK = max(1, (int) floor((float) ($knn['min_effective_neighbors'] ?? 3)) + 1);
        $maximumK = min((int) ($knn['k_cap'] ?? 65), (int) ($knn['min_train_size'] ?? 250));

        return [
            $target.'_candidates' => max(0, $maximumK - $minimumK + 1),
            $target.'_holdout' => 1,
            ...($target === 'outcome' ? ['outcome_ablation' => 2] : []),
        ];
    }
}
