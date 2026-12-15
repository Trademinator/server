<?php

namespace App\Domain\Intelligence;

use InvalidArgumentException;

/**
 * Resolve approved target implementations through the registry. Published
 * inference selects by stored identity, not the next training configuration.
 */
final class ProductionTargetSelector
{
    public function __construct(private ProductionAlgorithm $legacy) {}

    public static function supports(string $target, mixed $id): bool
    {
        return AlgorithmRegistry::current()->supportsProduction($target, $id);
    }

    public static function storedIdentity(array $model, string $target): mixed
    {
        return $model[$target]['algorithmic']['algorithm'] ?? WeightedKnnAlgorithm::ID;
    }

    /** Default KNN settings remain untouched. Only learner-local parameters may be overridden. */
    public static function overrides(array $config, string $target): array
    {
        $targetConfig = $config['targets'][$target] ?? [];
        if (! is_array($targetConfig)) {
            throw new InvalidArgumentException('Invalid '.$target.' learner configuration.');
        }
        $id = $targetConfig['algorithm'] ?? WeightedKnnAlgorithm::ID;
        $definition = AlgorithmRegistry::fromConfig($config)->production($target, $id);
        $settings = $targetConfig['settings'] ?? [];
        if (! is_array($settings)) {
            throw new InvalidArgumentException('Invalid '.$target.' learner settings.');
        }

        return $definition->productionOverrides($settings);
    }

    /** Include explicit target overrides in generation identity, preserving all default legacy generations. */
    public static function configurationIdentity(array $config): array
    {
        $identity = [];
        foreach (['outcome', 'action'] as $target) {
            $overrides = self::overrides($config, $target);
            $id = $config['targets'][$target]['algorithm'] ?? WeightedKnnAlgorithm::ID;
            if ($overrides !== [] || $id !== WeightedKnnAlgorithm::ID) {
                $identity[$target] = ['algorithm' => $id, 'settings' => $overrides];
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
        $definition = AlgorithmRegistry::fromConfig($config)->production($target, $config['targets'][$target]['algorithm'] ?? WeightedKnnAlgorithm::ID);
        $settings = $definition->targetSettings($config, $base, self::overrides($config, $target));

        return $definition->productionTarget($target, $settings);
    }

    /** Explicit environment settings cannot authorize an alternate learner. */
    public function forMarket(ProductionTargetPair $pair, ?array $head): ProductionTargetPair
    {
        if (($head['action']['algorithmic']['provenance']['policy'] ?? null) !== WeeklyAction::POLICY) {
            return $pair;
        }
        $action = WeeklyAction::restore($head);

        return new ProductionTargetPair($pair->outcome, $action, $pair->sharedSettings, [
            ...$pair->configurationIdentity, 'action' => ['algorithm' => $action->id(), 'weekly' => $action->settings()],
        ]);
    }

    public function forModel(array $model, ?array $fallback = null): ProductionTargetPair
    {
        return new ProductionTargetPair(
            $this->forTarget($model, 'outcome', $fallback),
            $this->forTarget($model, 'action', $fallback),
            $model['settings'] ?? $fallback,
        );
    }

    public function forTarget(array $model, string $target, ?array $fallback = null): ProductionTargetAlgorithm
    {
        if ($target === 'action' && ($model['action']['algorithmic']['provenance']['policy'] ?? null) === WeeklyAction::POLICY) {
            return WeeklyAction::restore($model);
        }
        $definition = AlgorithmRegistry::current()->production($target, self::storedIdentity($model, $target));
        $settings = $model[$target]['algorithmic']['settings'] ?? $model['settings'] ?? $fallback;
        if (! is_array($settings)) {
            throw new InvalidArgumentException('Missing frozen '.$target.' learner settings.');
        }

        return $definition->productionTarget($target, $settings);
    }
}
