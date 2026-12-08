<?php

namespace App\Domain\Intelligence;

use Rubix\ML\Classifiers\MultilayerPerceptron;
use Rubix\ML\NeuralNet\ActivationFunctions\ReLU;
use Rubix\ML\NeuralNet\Layers\Activation;
use Rubix\ML\NeuralNet\Layers\Dense;

final class NeuralNetworkDefinition extends RubixResearchDefinition implements TunableResearchLearner
{
    public function id(): string
    {
        return 'neural_network';
    }

    public function label(): string
    {
        return 'Multilayer Perceptron';
    }

    public function researchPolicy(): string
    {
        return 'rubix-mlp-fixed-v1';
    }

    protected function estimatorClass(): string
    {
        return MultilayerPerceptron::class;
    }

    protected function estimator(): MultilayerPerceptron
    {
        return $this->estimatorForSettings([]);
    }

    public function searchSettings(array $base): array
    {
        return array_map(static fn (array $units): array => [...$base, 'hidden_units' => $units], [[8, 4], [12, 8], [16, 12]]);
    }

    protected function estimatorForSettings(array $settings): MultilayerPerceptron
    {
        $units = $settings['hidden_units'] ?? ResearchAlgorithmParameters::HIDDEN_UNITS;

        return new MultilayerPerceptron(
            [new Dense($units[0]), new Activation(new ReLU), new Dense($units[1]), new Activation(new ReLU)],
            batchSize: ResearchAlgorithmParameters::BATCH_SIZE,
            epochs: ResearchAlgorithmParameters::EPOCHS, window: ResearchAlgorithmParameters::WINDOW);
    }

    public function fit(array $training, string $target, array $settings): array
    {
        $fallback = ! extension_loaded('tensor');
        if ($fallback) {
            set_error_handler(static fn (int $severity, string $message): bool => $severity === E_USER_WARNING && str_contains($message, 'Tensor C extension is not loaded'));
        }
        try {
            return parent::fit($training, $target, $settings);
        } finally {
            if ($fallback) {
                restore_error_handler();
            }
        }
    }

    public function parameters(int $trainingRows, array $settings = []): array
    {
        $parameter = AlgorithmDiagnostics::parameter(...);

        return [
            'hidden_units' => $parameter('Hidden layer units', 'integer_list', ($settings['hidden_units'] ?? ResearchAlgorithmParameters::HIDDEN_UNITS), 'fixed'),
            'activation' => $parameter('Hidden activation', 'text', 'ReLU', 'fixed'),
            'batch_size' => $parameter('Batch size', 'integer', ResearchAlgorithmParameters::BATCH_SIZE, 'fixed', ['min' => 1]),
            'epochs' => $parameter('Maximum epochs', 'integer', ResearchAlgorithmParameters::EPOCHS, 'fixed', ['min' => 1]),
            'window' => $parameter('Early stopping window', 'integer', ResearchAlgorithmParameters::WINDOW, 'fixed', ['min' => 0]),
        ];
    }

    public function statistics(array $state): array
    {
        $losses = $this->fitted($state)->losses() ?? [];

        return [
            'recorded_epochs' => AlgorithmDiagnostics::metric('Recorded training epochs', 'integer', count($losses)),
            'last_recorded_loss' => AlgorithmDiagnostics::metric('Last recorded training loss', 'number', $losses === [] ? null : end($losses)),
        ];
    }
}
