<?php

namespace App\Domain\News;

use App\Domain\Intelligence\AlgorithmRegistry;
use App\Domain\Intelligence\ResearchAlgorithmParameters;
use Rubix\ML\Classifiers\KNearestNeighbors;
use Rubix\ML\Classifiers\NaiveBayes;
use Rubix\ML\Classifiers\SoftmaxClassifier;
use Rubix\ML\Datasets\Labeled;
use Rubix\ML\Datasets\Unlabeled;
use Rubix\ML\Probabilistic;

final class NewsLearner
{
    public const MINIMUM = ['naive_bayes' => 100, 'softmax' => 250, 'weighted_knn' => 250, 'decision_tree' => 250, 'random_forest' => 500, 'neural_network' => 2000];

    /** @return array<string,array{string,int}> */
    public static function plans(int $n): array
    {
        $result = [];
        foreach (self::MINIMUM as $learner => $minimum) {
            if ($n < $minimum) {
                continue;
            }
            $sets = match ($learner) {
                'naive_bayes' => [3, 4],
                'decision_tree','random_forest' => [3, 4, 5, 6],
                default => range(1, 6),
            };
            foreach ($sets as $set) {
                $result["$learner.NEWS_F$set"] = [$learner, $set];
            }
        }

        return $result;
    }

    /** @param list<array{vector:list<float>,label:string}> $training */
    public static function fit(string $algorithm, array $training): Probabilistic
    {
        if (in_array($algorithm, ['neural_network', 'random_forest', 'decision_tree'], true)) {
            $learner = AlgorithmRegistry::current()->get($algorithm);

            return $learner->fit($training, 'outcome', [])['estimator'];
        }
        if ($algorithm === 'softmax' && ! extension_loaded('tensor')) {
            set_error_handler(static fn (int $severity, string $message): bool => $severity === E_USER_WARNING && str_contains($message, 'Tensor C extension is not loaded'));
            try {
                return self::classify($algorithm, $training);
            } finally {
                restore_error_handler();
            }
        }

        return self::classify($algorithm, $training);
    }

    private static function classify(string $algorithm, array $training): Probabilistic
    {
        $model = match ($algorithm) {
            'naive_bayes' => new NaiveBayes,
            'softmax' => new SoftmaxClassifier(batchSize: ResearchAlgorithmParameters::BATCH_SIZE, epochs: ResearchAlgorithmParameters::EPOCHS, window: ResearchAlgorithmParameters::WINDOW),
            'weighted_knn' => new KNearestNeighbors(ResearchAlgorithmParameters::k(count($training)), true),
            default => throw new \InvalidArgumentException('Unknown News learner'),
        };
        $samples = array_column($training, 'vector');
        if ($model instanceof NaiveBayes) {
            $samples = array_map(self::categories(...), $samples);
        }
        $model->train(new Labeled($samples, array_column($training, 'label')));

        return $model;
    }

    private static function categories(array $vector): array
    {
        return array_map(static fn ($x): string => match (true) {
            $x <= -1 => 'very_low', $x < 0 => 'low', $x == 0 => 'zero', $x < 1 => 'present', default => 'high'
        }, $vector);
    }

    public static function scores(Probabilistic $model, array $vector): array
    {
        $sample = $model instanceof NaiveBayes ? self::categories($vector) : $vector;

        return $model->proba(new Unlabeled([$sample]))[0];
    }
}
