<?php

namespace App\Domain\Intelligence;

use InvalidArgumentException;
use RuntimeException;

/** Common selective-classification accounting; chart truncation never changes metrics. */
final class FairTournamentMetrics
{
    public const VERSION = 'fair-selective-metrics-v1';

    public static function observation(array $row, string $target, array $classes, array $scores, float $minimum): array
    {
        $actual = $row[$target] ?? null;
        if (! in_array($actual, $classes, true)) {
            throw new InvalidArgumentException('Invalid held-out target label.');
        }

        return ['decision_at_ms' => $row['decision_at_ms'], 'actual' => $actual, ...self::prediction($classes, $scores, $minimum)];
    }

    public static function prediction(array $classes, array $scores, float $minimum): array
    {
        foreach ($scores as $class => $score) {
            if (! in_array($class, $classes, true) || (! is_int($score) && ! is_float($score))
                || ! is_finite((float) $score) || $score < 0 || $score > 1) {
                throw new RuntimeException('Invalid learner probability distribution.');
            }
        }
        if ($scores !== [] && abs(array_sum($scores) - 1.0) > 1e-6) {
            throw new RuntimeException('Learner probabilities do not sum to one.');
        }
        // Canonical tie handling; a tie is never a supported prediction.
        ksort($scores, SORT_STRING);
        arsort($scores, SORT_NUMERIC);
        $values = array_values($scores);
        $prediction = array_key_first($scores);
        $confidence = $values[0] ?? null;
        $tie = isset($values[1]) && abs($values[0] - $values[1]) < 1e-12;
        $supported = $prediction !== null && ! $tie && $confidence >= $minimum;

        return [
            'predicted' => $supported ? $prediction : null, 'confidence' => $confidence,
            'supported' => $supported, 'reason' => $supported ? 'supported' : ($scores === [] ? 'no_supported_distribution' : ($tie ? 'tied_votes' : 'weak_consensus')),
        ];
    }

    public static function summarize(array $observations, string $target, array $classes): array
    {
        $actual = array_fill_keys($classes, 0);
        $abstained = $actual;
        $confusion = array_fill_keys($classes, $actual);
        $bins = array_fill(0, 5, ['samples' => 0, 'correct' => 0, 'confidence_sum' => 0.0]);
        $supported = $correct = $directional = $directionalCorrect = $actualDirectional = 0;
        foreach ($observations as $point) {
            $label = $point['actual'];
            $actual[$label]++;
            $actualDirectional += (int) ($target === 'action' && $label !== 'hodl');
            if (! $point['supported']) {
                $abstained[$label]++;

                continue;
            }
            $prediction = $point['predicted'];
            $confidence = $point['confidence'];
            $hit = (int) ($label === $prediction);
            $supported++;
            $correct += $hit;
            $confusion[$label][$prediction]++;
            if ($target === 'action' && $prediction !== 'hodl') {
                $directional++;
                $directionalCorrect += $hit;
            }
            $bin = min(4, (int) floor($confidence * 5));
            $bins[$bin]['samples']++;
            $bins[$bin]['correct'] += $hit;
            $bins[$bin]['confidence_sum'] += $confidence;
        }

        $perClass = [];
        foreach ($classes as $class) {
            $tp = $confusion[$class][$class];
            $predicted = array_sum(array_column($confusion, $class));
            $precision = $predicted ? $tp / $predicted : null;
            $recall = $actual[$class] ? $tp / $actual[$class] : null;
            // Abstentions count against recall. Absent classes contribute zero
            // to the fixed-class macro F1; denominators remain visible.
            $f1 = $precision !== null && $recall !== null && $precision + $recall > 0 ? 2 * $precision * $recall / ($precision + $recall) : 0.0;
            $perClass[$class] = ['actual' => $actual[$class], 'predicted' => $predicted, 'correct' => $tp,
                'abstained' => $abstained[$class], 'precision' => $precision, 'recall' => $recall, 'f1' => $f1];
        }
        $n = count($observations);
        $macro = $n ? array_sum(array_column($perClass, 'f1')) / count($classes) : null;
        $precision = $target === 'action' && $directional ? $directionalCorrect / $directional : null;

        return [
            'status' => $n ? 'evaluated' : 'insufficient_history',
            'score' => $target === 'outcome' ? $macro : $precision,
            'macro_f1' => $macro, 'directional_precision' => $precision,
            'directional_predictions' => $directional, 'directional_correct' => $directionalCorrect,
            'directional_recall' => $target === 'action' && $actualDirectional ? $directionalCorrect / $actualDirectional : null,
            'directional_wilson_lower_95' => $target === 'action' ? self::wilson($directionalCorrect, $directional) : null,
            'evaluated' => $n, 'supported' => $supported, 'abstained' => $n - $supported, 'correct' => $correct,
            'coverage' => $n ? $supported / $n : null,
            'accuracy_all_rows' => $n ? $correct / $n : null,
            'accuracy_supported' => $supported ? $correct / $supported : null,
            'confusion' => $confusion, 'per_class' => $perClass,
            'calibration_basis' => 'all_supported_observations_not_chart_trace',
            'calibration_counts' => $bins, 'calibration' => self::calibration($bins),
            'calibration_error' => self::calibrationError($bins),
            'observations_sha256' => ComparisonDigest::hash($observations),
            'trace' => array_slice($observations, -180),
        ];
    }

    public static function pooledCalibration(array $folds): array
    {
        $bins = array_fill(0, 5, ['samples' => 0, 'correct' => 0, 'confidence_sum' => 0.0]);
        foreach ($folds as $fold) {
            foreach (($fold['calibration_counts'] ?? []) as $i => $bin) {
                foreach (['samples', 'correct', 'confidence_sum'] as $key) {
                    $bins[$i][$key] += $bin[$key];
                }
            }
        }

        return ['bins' => self::calibration($bins), 'error' => self::calibrationError($bins), 'supported' => array_sum(array_column($bins, 'samples'))];
    }

    private static function calibration(array $bins): array
    {
        return array_map(static fn (array $bin): array => [
            'samples' => $bin['samples'], 'accuracy' => $bin['samples'] ? $bin['correct'] / $bin['samples'] : null,
            'mean_confidence' => $bin['samples'] ? $bin['confidence_sum'] / $bin['samples'] : null,
        ], $bins);
    }

    private static function calibrationError(array $bins): ?float
    {
        $n = array_sum(array_column($bins, 'samples'));
        if ($n === 0) {
            return null;
        }
        $error = 0.0;
        foreach ($bins as $bin) {
            $error += abs($bin['correct'] - $bin['confidence_sum']);
        }

        return $error / $n;
    }

    public static function wilson(int $correct, int $n): ?float
    {
        if (! $n) {
            return null;
        }
        $p = $correct / $n;
        $z = 1.959963984540054;

        return max(0.0, ($p + $z * $z / (2 * $n) - $z * sqrt(($p * (1 - $p) + $z * $z / (4 * $n)) / $n)) / (1 + $z * $z / $n));
    }

    public static function baseline(array $train, array $test, string $target, array $classes): array
    {
        $counts = array_count_values(array_column($train, $target));
        if ($target === 'action') {
            $counts = array_intersect_key($counts, array_flip(['buy', 'sell']));
        }
        ksort($counts, SORT_STRING);
        arsort($counts, SORT_NUMERIC);
        $class = array_key_first($counts);
        $points = array_map(static fn (array $row): array => self::observation($row, $target, $classes, $class === null ? [] : [$class => 1.0], 0.6), $test);

        return ['class' => $class, ...self::summarize($points, $target, $classes)];
    }
}
