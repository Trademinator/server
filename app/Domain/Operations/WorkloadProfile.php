<?php

namespace App\Domain\Operations;

final class WorkloadProfile
{
    private static function bucket(int $n): int
    {
        return $n <= 0 ? 0 : (int) ceil(log($n, 2)) + 1;
    }

    // Names come from registered definitions. No per-algorithm switch or training data in Redis.
    public static function tournament(string $algorithm, string $target, string $variant, array $split, array $cohort, array $plan): string
    {
        $parameters = $plan['splits'][$split['split_sha256']]['parameters'] ?? [];
        $width = count($cohort['rows'][0]['vector'] ?? []);

        return substr($algorithm, 0, 64).':'.hash('xxh128', serialize([$algorithm, $target, $variant,
            self::bucket(count($split['train'])), self::bucket(count($split['test'])), $width, $parameters]));
    }

    public static function name(array $row): string
    {
        $options = $row['options'] ?? [];
        $fields = [];
        foreach (['effortHint', 'schema', 'mode', 'source'] as $field) {
            if (isset($options[$field])) {
                $fields[$field] = $options[$field];
            }
        }
        foreach (['maxRows', 'chunkCandles'] as $field) {
            if (isset($options[$field])) {
                $fields[$field] = self::bucket((int) $options[$field]);
            }
        }
        if (isset($options['fromMs'],$options['toMs'])) {
            $fields['span'] = self::bucket((int) $options['toMs'] - (int) $options['fromMs']);
        }
        if (isset($row['period'])) {
            $fields['period'] = $row['period'];
        }
        if ($row['name'] === 'TrainMarketIntelligence') {
            $fields['market'] = [$row['exchange'] ?? null, $row['symbol'] ?? null];
            $fields['targets'] = config('intelligence.targets');
        }

        return $row['name'].($fields ? ':'.hash('xxh128', serialize($fields)) : '');
    }
}
