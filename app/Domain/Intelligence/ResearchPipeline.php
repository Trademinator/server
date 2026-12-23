<?php

namespace App\Domain\Intelligence;

use Closure;
use Generator;
use InvalidArgumentException;
use RuntimeException;

/** Keep the holdout labels out of every learner, including extension definitions. */
final class ResearchPipeline
{
    private const INPUTS = ['vector' => true, 'feature_weights' => true, 'decision_at_ms' => true];

    public static function training(array $rows, string $target): array
    {
        $classes = TournamentComparison::TARGETS[$target] ?? throw new InvalidArgumentException('Unknown learner target.');
        $availability = $target === 'action' ? 'action_label_available_at_ms' : 'label_available_at_ms';
        $training = [];
        $width = null;
        $unitWeights = null;
        foreach ($rows as $row) {
            $width ??= count($row['vector']);
            self::validate($row, $width);
            if (! in_array($row[$target] ?? null, $classes, true) || ! is_int($row[$availability] ?? null)) {
                throw new InvalidArgumentException('Invalid target label or availability.');
            }
            $training[] = ['vector' => $row['vector'], 'feature_weights' => ($row['feature_weights'] ?? []) ?: ($unitWeights ??= array_fill(0, $width, 1.0)),
                'decision_at_ms' => $row['decision_at_ms'], 'label_available_at_ms' => $row[$availability], 'label' => $row[$target]];
        }

        return $training;
    }

    private static function validate(array $row, int $width): void
    {
        if (! $width || ! is_int($row['decision_at_ms'] ?? null)) {
            throw new InvalidArgumentException('Missing vector or decision timestamp.');
        }
        foreach ([$row['vector'], $row['feature_weights'] ?? []] as $index => $values) {
            if ($index === 1 && $values === []) {
                continue;
            }
            if (! is_array($values) || ! array_is_list($values) || count($values) !== $width) {
                throw new InvalidArgumentException('Unequal feature dimensions.');
            }
            foreach ($values as $value) {
                if ((! is_int($value) && ! is_float($value)) || ! is_finite($value)) {
                    throw new InvalidArgumentException('Non-finite feature or weight.');
                }
            }
        }
    }

    /** Produce one bounded batch at a time, including for generators. */
    public static function batches(iterable $rows, int $size = 50): Generator
    {
        if ($size < 1) {
            throw new InvalidArgumentException('Batch size must be positive.');
        }
        $batch = [];
        foreach ($rows as $row) {
            $batch[] = $row;
            if (count($batch) === $size) {
                yield $batch;
                $batch = [];
            }
        }
        if ($batch !== []) {
            yield $batch;
        }
    }

    public static function predictor(ResearchLearnerDefinition $definition, array $state, string $target, array $settings, int $width): Closure
    {
        $predict = $definition instanceof PreparesInference ? $definition->prepareInference($state, $target, $settings)
            : static fn (array $queries): array => $definition->probabilities($state, $queries, $target, $settings);

        return static function (array $batch) use ($predict, $width): array {
            $queries = [];
            foreach ($batch as $row) {
                self::validate($row, $width);
                $queries[] = array_intersect_key($row, self::INPUTS);
            }
            $result = $predict($queries);
            if (! array_is_list($result) || count($result) !== count($batch)) {
                throw new RuntimeException('Learner did not return one distribution per observation.');
            }

            return $result;
        };
    }
}
