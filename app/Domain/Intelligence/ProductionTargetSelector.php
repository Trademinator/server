<?php

namespace App\Domain\Intelligence;

use InvalidArgumentException;

/**
 * Explicit production allow-list. The extensible registry and additional
 * learner storage/qualification are subsequent milestones.
 */
final class ProductionTargetSelector
{
    public function __construct(private ProductionAlgorithm $legacy) {}

    public static function supports(string $target, mixed $id): bool
    {
        return in_array($target, ['outcome', 'action'], true) && $id === WeightedKnnAlgorithm::ID;
    }

    public static function storedIdentity(array $model, string $target): mixed
    {
        return $model[$target]['algorithmic']['algorithm'] ?? WeightedKnnAlgorithm::ID;
    }

    /** Default KNN settings remain untouched. Only learner-local parameters may be overridden. */
    public static function overrides(array $config, string $target): array
    {
        $definition = $config['targets'][$target] ?? [];
        if (! is_array($definition)) {
            throw new InvalidArgumentException('Invalid '.$target.' learner configuration.');
        }
        $id = $definition['algorithm'] ?? WeightedKnnAlgorithm::ID;
        if (! self::supports($target, $id)) {
            throw new InvalidArgumentException('Unsupported production algorithm for '.$target.'. Research learners are not enabled.');
        }
        $settings = $definition['settings'] ?? [];
        if (! is_array($settings) || array_diff(array_keys($settings), ['k_cap', 'max_distance', 'min_effective_neighbors', 'min_confidence']) !== []) {
            throw new InvalidArgumentException('Unsupported '.$target.' learner settings.');
        }
        foreach ($settings as $name => $value) {
            if ($name === 'k_cap') {
                if (! is_int($value) || $value < 1) {
                    throw new InvalidArgumentException('Invalid '.$target.' K search cap.');
                }
            } elseif ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value)
                || match ($name) {
                    'max_distance' => $value <= 0 || $value > 1,
                    'min_effective_neighbors' => $value < 1,
                    'min_confidence' => $value < 0.5 || $value > 1,
                }) {
                throw new InvalidArgumentException('Invalid '.$target.' learner threshold.');
            }
        }
        ksort($settings);

        return $settings;
    }

    /** Include explicit target overrides in generation identity, preserving all default legacy generations. */
    public static function configurationIdentity(array $config): array
    {
        $identity = [];
        foreach (['outcome', 'action'] as $target) {
            $overrides = self::overrides($config, $target);
            if ($overrides !== []) {
                $identity[$target] = ['algorithm' => WeightedKnnAlgorithm::ID, 'settings' => $overrides];
            }
        }

        return $identity;
    }

    public function forTraining(): ProductionTargetPair
    {
        $config = (array) config('intelligence');
        $base = $this->legacy->settings();

        return new ProductionTargetPair(
            $this->configuredTarget($config, 'outcome', $base),
            $this->configuredTarget($config, 'action', $base),
            $base, self::configurationIdentity($config),
        );
    }

    private function configuredTarget(array $config, string $target, array $base): ProductionTargetAlgorithm
    {
        $settings = array_replace($base, self::overrides($config, $target));
        // Reuse actual learner validation. Do not silently clamp or substitute.
        new WeightedKnn($settings['max_distance'], $settings['min_effective_neighbors'], $settings['min_confidence']);

        return new WeightedKnnTarget($this->legacy, $target, $settings);
    }

    public function forModel(array $model, ?array $fallback = null): ProductionTargetPair
    {
        return new ProductionTargetPair(
            $this->storedTarget($model, 'outcome', $fallback),
            $this->storedTarget($model, 'action', $fallback),
            $model['settings'] ?? $fallback,
        );
    }

    private function storedTarget(array $model, string $target, ?array $fallback): ProductionTargetAlgorithm
    {
        if (! self::supports($target, self::storedIdentity($model, $target))) {
            throw new InvalidArgumentException('Unsupported stored production algorithm for '.$target.'.');
        }
        $settings = $model[$target]['algorithmic']['settings'] ?? $model['settings'] ?? $fallback;
        if (! is_array($settings)) {
            throw new InvalidArgumentException('Missing frozen '.$target.' learner settings.');
        }

        return new WeightedKnnTarget($this->legacy, $target, $settings);
    }
}
