<?php

namespace App\Console\Commands;

use App\Domain\Intelligence\AlgorithmRegistry;
use Illuminate\Console\Command;

final class ListIntelligenceAlgorithms extends Command
{
    protected $signature = 'trademinator:algorithms {--json : Include policies, parameter definitions, and persistence requirements}';

    protected $description = 'Inspect registered intelligence learners and their research and production capabilities';

    public function handle(): int
    {
        $definitions = AlgorithmRegistry::current()->describe((array) config('intelligence', []));
        if ($this->option('json')) {
            $this->line(json_encode($definitions, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->table(['Algorithm', 'Label', 'Targets', 'Research', 'Production approved'], array_map(
            static fn (array $definition): array => [
                $definition['id'], $definition['label'], implode(', ', $definition['targets']),
                $definition['research'] === null ? 'No' : 'Yes',
                implode(', ', $definition['production']['approved_targets']) ?: 'No',
            ], array_values($definitions)
        ));

        return self::SUCCESS;
    }
}
