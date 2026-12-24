<?php

namespace App\Domain\Operations;

use App\Domain\Intelligence\TrainingRuntime;
use Illuminate\Validation\ValidationException;

final class TrainingSettings
{
    public const FIELDS = [
        'algorithm_seconds' => 'Per algorithm run',
        'dataset_seconds' => 'Dataset preparation',
        'job_timeout_floor' => 'Minimum job timeout',
        'redis_retry_floor' => 'Minimum Redis retry interval',
    ];

    public static function limits(array $values): array
    {
        foreach (self::FIELDS as $key => $label) {
            $minimum = str_ends_with($key, '_floor') ? 0 : 60;
            if (! is_int($values[$key] ?? null) || $values[$key] < $minimum || $values[$key] > 2147483347) {
                throw ValidationException::withMessages([$key => "$label must be a whole number between $minimum and 2147483347."]);
            }
        }
        $limits = TrainingRuntime::limits(
            array_replace(config('intelligence'), ['max_seconds' => $values['algorithm_seconds'], 'job_timeout' => $values['job_timeout_floor']]),
            config('lead_lag'), config('human_training'),
            array_replace(config('research'), ['dataset_max_seconds' => $values['dataset_seconds']]),
        );
        if ($limits['retry_after'] > 2147483647) {
            throw ValidationException::withMessages(['algorithm_seconds' => 'The combined timeout exceeds the supported queue interval.']);
        }
        $limits['redis_retry_after'] = max($values['redis_retry_floor'], $limits['retry_after']);

        return $limits;
    }

    public static function apply(array $values): void
    {
        $limits = self::limits($values);
        config([
            'platform.training_limits' => $values,
            'intelligence.max_seconds' => $values['algorithm_seconds'],
            'research.dataset_max_seconds' => $values['dataset_seconds'],
            'intelligence.job_timeout' => $limits['job_timeout'],
            'queue.connections.redis.retry_after' => $limits['redis_retry_after'],
            'queue.connections.database.retry_after' => max($limits['retry_after'], (int) config('queue.training_floors.database', 2400)),
            'queue.connections.beanstalkd.retry_after' => max($limits['retry_after'], (int) config('queue.training_floors.beanstalkd', 2400)),
        ]);
    }
}
