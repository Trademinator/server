<?php

namespace App\Domain\Intelligence;

use InvalidArgumentException;

/** Code-owned definitions, separate from persisted results and promotion decisions. */
final class AlgorithmRegistry
{
    private const BUILT_INS = [
        WeightedKnnDefinition::class, DecisionTreeDefinition::class,
        RandomForestDefinition::class, NeuralNetworkDefinition::class,
    ];

    // Registration alone cannot grant production authorization.
    private const PRODUCTION_APPROVED = ['weighted_knn'];

    /** @var array<string, AlgorithmDefinition> */
    private array $definitions = [];

    public function __construct(array $additionalDefinitions = [])
    {
        foreach ([...self::BUILT_INS, ...$additionalDefinitions] as $class) {
            if (! is_string($class) || ! is_subclass_of($class, AlgorithmDefinition::class)) {
                throw new InvalidArgumentException('Invalid algorithm definition class.');
            }
            $definition = new $class;
            $id = $definition->id();
            $targets = $definition->targets();
            if (! preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $id) || isset($this->definitions[$id])
                || $definition->label() === '' || $targets === [] || count(array_unique($targets)) !== count($targets)
                || array_diff($targets, ['outcome', 'action']) !== []) {
                throw new InvalidArgumentException('Invalid or duplicate algorithm definition: '.$id);
            }
            if (! $definition instanceof ResearchLearnerDefinition && ! $definition instanceof ProductionLearnerDefinition) {
                throw new InvalidArgumentException('Algorithm must declare an executable learner capability: '.$id);
            }
            $this->definitions[$id] = $definition;
        }
    }

    /** Pure configuration entrypoint, including while queue configuration is loaded. */
    public static function fromConfig(array $intelligence): self
    {
        $extra = $intelligence['algorithm_definitions'] ?? [];
        if (! is_array($extra) || ! array_is_list($extra)) {
            throw new InvalidArgumentException('Algorithm definitions must be a list of code-owned classes.');
        }

        return new self($extra);
    }

    public static function current(): self
    {
        return self::fromConfig(app()->bound('config') ? (array) config('intelligence', []) : []);
    }

    public function get(mixed $id): ?AlgorithmDefinition
    {
        return is_string($id) ? ($this->definitions[$id] ?? null) : null;
    }

    public function researchIds(string $target): array
    {
        return array_keys(array_filter($this->definitions, static fn (AlgorithmDefinition $definition): bool => $definition instanceof ResearchLearnerDefinition && in_array($target, $definition->targets(), true)));
    }

    public function research(mixed $id, string $target): ResearchLearnerDefinition
    {
        $definition = $this->get($id);
        if (! $definition instanceof ResearchLearnerDefinition || ! in_array($target, $definition->targets(), true)) {
            throw new InvalidArgumentException('Invalid tournament candidate.');
        }

        return $definition;
    }

    public function supportsProduction(string $target, mixed $id): bool
    {
        $definition = $this->get($id);

        return $definition instanceof ProductionLearnerDefinition
            && in_array($id, self::PRODUCTION_APPROVED, true)
            && in_array($target, $definition->targets(), true)
            && is_subclass_of($definition->productionStorage(), ProductionModelStorage::class)
            && $definition->productionStorageFormat() !== '';
    }

    public function production(string $target, mixed $id): ProductionLearnerDefinition
    {
        if (! $this->supportsProduction($target, $id)) {
            throw new InvalidArgumentException('Unsupported production algorithm for '.$target.'. Research learners are not enabled.');
        }

        return $this->get($id);
    }

    /** Only code-approved definitions can name a storage implementation. */
    public function storage(string $target, string $id): ProductionModelStorage
    {
        $definition = $this->production($target, $id);
        $storage = app($definition->productionStorage());
        if (! $storage instanceof ProductionModelStorage || $storage->formatVersion() !== $definition->productionStorageFormat()
            || ! $storage->supportsFormat($storage->formatVersion())) {
            throw new InvalidArgumentException('Incompatible production storage contract.');
        }

        return $storage;
    }

    public function describe(array $intelligence): array
    {
        $result = [];
        foreach ($this->definitions as $id => $definition) {
            $research = $definition instanceof ResearchLearnerDefinition;
            $production = $definition instanceof ProductionLearnerDefinition;
            $approved = array_values(array_filter($definition->targets(), fn (string $target): bool => $this->supportsProduction($target, $id)));
            $result[$id] = [
                'id' => $id, 'label' => $definition->label(), 'targets' => $definition->targets(),
                'research' => $research ? [
                    'policy' => $definition->researchPolicy(), 'shadow_format' => $definition->shadowFormat(),
                    'validation' => array_combine($definition->targets(), array_map(ResearchAlgorithmParameters::validationThresholds(...), $definition->targets())),
                    'parameters' => $definition->parameters(0, $definition->researchSettings($intelligence)),
                ] : null,
                'production' => [
                    'approved_targets' => $approved,
                    'declared_targets' => $production ? $definition->targets() : [],
                    'policies' => $production ? array_combine($definition->targets(), array_map($definition->productionPolicy(...), $definition->targets())) : [],
                    'storage' => $production ? $definition->productionStorage() : null,
                    'storage_format' => $production ? $definition->productionStorageFormat() : null,
                    'validation' => $production ? array_combine($definition->targets(),
                        array_map(fn (string $target): array => $definition->productionValidation($target, $intelligence), $definition->targets())) : [],
                    'parameters' => $production ? $definition->productionParameters() : [],
                ],
            ];
        }

        return $result;
    }

    public static function productionRunCounts(array $intelligence): array
    {
        $registry = self::fromConfig($intelligence);
        $runs = [];
        foreach (['outcome', 'action'] as $target) {
            try {
                $definition = $registry->production($target, $intelligence['targets'][$target]['algorithm'] ?? WeightedKnnAlgorithm::ID);
                $overrides = $definition->productionOverrides($intelligence['targets'][$target]['settings'] ?? []);
            } catch (InvalidArgumentException|\TypeError) {
                // Preserve existing worker/inference boot when a future target is unapproved.
                $definition = $registry->production($target, WeightedKnnAlgorithm::ID);
                $overrides = [];
            }
            foreach ($definition->productionRuns($target, $intelligence, $overrides) as $key => $count) {
                $runs[$key] = ($runs[$key] ?? 0) + $count;
            }
        }

        return $runs;
    }
}
