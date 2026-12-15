<?php

namespace App\View;

use App\Domain\Intelligence\AlgorithmDiagnostics;
use App\Domain\Intelligence\IntelligenceTrainer;
use App\Helpers\Decimal;

final class IntelligencePresentation
{
    public static function algorithm(?array $report, string $target): string
    {
        $automatic = $report[$target]['algorithmic'] ?? [];
        $explicit = $automatic['algorithm'] ?? null;
        if ($explicit !== null) {
            return is_string($explicit) ? $explicit : 'unknown';
        }
        $key = $target === 'outcome' ? 'k' : 'action_k';
        $selection = $target === 'outcome' ? 'selection' : 'action_selection';
        if (array_filter($automatic, static fn ($value): bool => $value !== null) !== []
            || array_key_exists($key, $report ?? []) || isset($report[$selection])
            || (isset($report[$target]['status']) && ($report['validation_version'] ?? null) === IntelligenceTrainer::VERSION)) {
            return 'weighted_knn';
        }

        return 'unknown';
    }

    public static function targetLabel(?array $report, string $target): string
    {
        $algorithm = self::algorithm($report, $target);

        return match ($algorithm) {
            'unknown' => ucfirst($target),
            'weighted_knn' => ucfirst($target).' KNN',
            default => ucfirst($target).' · '.AlgorithmDiagnostics::label($algorithm),
        };
    }

    public static function diagnostics(?array $report, string $target): array
    {
        $report ??= [];
        if (self::algorithm($report, $target) === 'weighted_knn' && ! isset($report[$target]['algorithmic']['algorithm'])) {
            $report[$target]['algorithmic']['algorithm'] = 'weighted_knn';
        }

        if (self::algorithm($report, $target) === 'weighted_knn') {
            $legacy = $target === 'outcome' ? 'k' : 'action_k';
            if (isset($report[$legacy]) && is_string($report[$legacy]) && ctype_digit($report[$legacy])) {
                $report[$legacy] = (int) $report[$legacy];
            }
        }

        return AlgorithmDiagnostics::production($report, $target);
    }

    /** Format recorded values without interpreting missing measurements as zero. */
    public static function value(array $field, array $featureKeys = []): string
    {
        $value = $field['value'] ?? null;
        $format = $field['format'] ?? $field['type'] ?? 'text';
        if ($value === null) {
            return 'Not recorded';
        }
        if ($format === 'boolean') {
            return is_bool($value) ? ($value ? 'Yes' : 'No') : 'Not recorded';
        }
        if (in_array($format, ['integer_list', 'number_list'], true)) {
            if (! is_array($value) || $value === []) {
                return 'Not recorded';
            }
            $parts = [];
            foreach ($value as $index => $item) {
                $formatted = self::value(['value' => $item, 'format' => $format === 'integer_list' ? 'integer' : 'number']);
                $parts[] = $format === 'number_list' && isset($featureKeys[$index])
                    ? $featureKeys[$index].': '.$formatted : $formatted;
            }

            return implode(' · ', $parts);
        }
        if (in_array($format, ['integer', 'number', 'percent', 'milliseconds', 'megabytes'], true)) {
            if (! is_numeric($value) || ! is_finite((float) $value)) {
                return 'Not recorded';
            }

            return match ($format) {
                'integer' => Decimal::format($value),
                'percent' => Decimal::format((float) $value * 100, 2).'%',
                'milliseconds' => Decimal::format($value, 1).' ms',
                'megabytes' => Decimal::format($value, 1).' MB',
                default => isset($field['decimals']) ? Decimal::format($value, (int) $field['decimals']) : rtrim(rtrim(Decimal::format($value, 6), '0'), '.'),
            };
        }

        return is_string($value) ? $value : 'Not recorded';
    }

    public static function brief(array $diagnostics): array
    {
        $fields = array_filter($diagnostics['parameters'] ?? [], static fn (array $field): bool => ($field['mode'] ?? null) === 'tuned' || (($field['mode'] ?? null) === 'fixed'
                && in_array($field['type'] ?? null, ['integer', 'integer_list', 'number'], true)));

        return array_slice($fields, 0, 3, true);
    }

    public static function primaryMetric(array $diagnostics): ?array
    {
        $key = $diagnostics['validation']['primary_metric'] ?? null;

        return is_string($key) ? ($diagnostics['validation']['metrics'][$key] ?? null) : null;
    }

    public static function component(array $signal, string $target, ?array $report = null): ?array
    {
        $current = $signal['scoring'][$target] ?? null;
        if (is_array($current)) {
            return $current;
        }
        $algorithm = self::algorithm($report, $target);
        $recorded = $signal['algorithm_diagnostics'][$target]['algorithm'] ?? null;
        if (($recorded ?? $algorithm) === 'weighted_knn' || ($recorded === null && $report === null)) {
            $legacy = $signal[$target.'_knn'] ?? null;

            return is_array($legacy) ? $legacy : null;
        }

        return null;
    }

    public static function actionOnly(array $signal): bool
    {
        return ($signal['scoring']['version'] ?? null) === 'action-only-v1';
    }

    public static function outcomeForecast(array $signal, ?array $report = null): string
    {
        $outcome = self::component($signal, 'outcome', $report);
        if ($outcome === null) {
            return 'Not recorded';
        }
        if (($outcome['reason'] ?? null) !== 'supported') {
            return 'Unavailable';
        }

        return ucwords(str_replace('_', ' ', $outcome['outcome'] ?? 'unknown'));
    }

    /** Historical signals never inherit the identity of today's production model. */
    public static function prediction(array $signal, string $target, ?array $report = null): array
    {
        $recorded = $signal['algorithm_diagnostics'][$target] ?? null;
        $valid = is_array($recorded) && ($recorded['version'] ?? null) === AlgorithmDiagnostics::VERSION
            && ($recorded['target'] ?? null) === $target && is_string($recorded['algorithm'] ?? null)
            && ($report === null || self::algorithm($report, $target) === $recorded['algorithm']);
        $algorithm = $valid ? $recorded['algorithm'] : self::algorithm($report, $target);
        if ($report === null && $algorithm === 'unknown' && isset($signal[$target.'_knn'])) {
            $algorithm = 'weighted_knn';
        }
        $component = self::component($signal, $target, $report);
        $automatic = $component['sources']['components']['algorithmic'] ?? [];
        $metrics = $valid ? ($recorded['metrics'] ?? []) : [];
        if (! $valid && $algorithm === 'weighted_knn' && $component !== null) {
            $metrics = $automatic !== [] ? $automatic : $component;
        }
        $definitions = [
            'confidence' => ['Confidence', 'percent'],
            ...($algorithm === 'weighted_knn' ? [
                'neighbors' => ['Neighbors', 'integer'],
                'effective_neighbors' => ['Effective neighbors', 'number'],
                'similarity' => ['Similarity', 'percent'],
            ] : []),
        ];
        $fields = [];
        foreach ($metrics as $key => $value) {
            if (is_array($value) && isset($value['label']) && array_key_exists('value', $value)) {
                $fields[$key] = $value;
            } elseif (isset($definitions[$key]) && is_numeric($value)) {
                $fields[$key] = AlgorithmDiagnostics::metric($definitions[$key][0], $definitions[$key][1], (float) $value);
                if ($key === 'effective_neighbors') {
                    $fields[$key]['decimals'] = 1;
                }
            }
        }
        if ($algorithm !== 'weighted_knn') {
            $fields = array_diff_key($fields, array_flip(['neighbors', 'effective_neighbors', 'similarity']));
        }

        return ['algorithm' => $algorithm, 'label' => AlgorithmDiagnostics::label($algorithm),
            'component' => $component, 'metrics' => $fields,
            'reason' => ($valid ? $recorded['reason'] ?? null : null) ?? $automatic['reason'] ?? $component['reason'] ?? null,
            'source' => $valid || $automatic !== [] ? 'Automatic evidence' : 'Recorded component evidence',
            'automatic_only' => $valid || $automatic !== [] || (($component['sources']['effective_weights']['algorithmic'] ?? null) === 1
                || ($component['sources']['effective_weights']['algorithmic'] ?? null) === 1.0),
        ];
    }
}
