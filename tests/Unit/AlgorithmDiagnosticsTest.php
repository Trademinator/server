<?php

use App\Domain\Intelligence\AlgorithmDiagnostics;

it('describes historical target settings without substituting current defaults for unrecorded values', function () {
    $report = [
        'settings' => ['max_distance' => 0.12],
        'k' => 11,
        'action_k' => 9,
        'outcome' => ['algorithmic' => ['k' => null, 'selection' => ['k_min' => 4, 'k_max' => 12],
            'holdout' => ['macro_f1' => 0.41, 'coverage' => 0.3]]],
        'action' => ['algorithmic' => ['k' => 9, 'holdout' => ['semantic_precision' => 0.7, 'coverage' => 0.2]]],
    ];

    $outcome = AlgorithmDiagnostics::production($report, 'outcome');
    $action = AlgorithmDiagnostics::production($report, 'action');

    expect($outcome['source'])->toBe('legacy_report')
        ->and($outcome['parameters']['k']['value'])->toBeNull()
        ->and($outcome['parameters']['max_distance']['value'])->toBe(0.12)
        ->and($outcome['parameters']['min_confidence']['value'])->toBeNull()
        ->and($outcome['parameters']['distance_metric']['value'])->toBeNull()
        ->and($outcome['optimization']['ranges']['k'])->toBe(['min' => 4, 'max' => 12, 'step' => 1])
        ->and($outcome['validation']['metrics']['supported_macro_f1']['value'])->toBe(0.41)
        ->and($outcome['validation']['metrics']['coverage']['label'])->toBe('Supported prediction coverage');
    expect($action['parameters']['k']['value'])->toBe(9)
        ->and($action['validation']['metrics']['semantic_precision']['value'])->toBe(0.7)
        ->and($action['validation']['metrics']['coverage']['label'])->toBe('BUY/SELL prediction coverage');
});

it('does not attach KNN fields to an explicit different learner or a missing target', function () {
    $report = ['k' => 13, 'outcome' => ['algorithmic' => ['algorithm' => 'random_forest', 'status' => 'ready']]];
    $outcome = AlgorithmDiagnostics::production($report, 'outcome');
    $action = AlgorithmDiagnostics::production($report, 'action');

    expect($outcome['algorithm'])->toBe('random_forest')
        ->and($outcome['parameters'])->toBe([])
        ->and($action['algorithm'])->toBe('unknown')
        ->and($action['parameters'])->toBe([]);
});

it('does not invent historical research hyperparameters or treat a failed run as measured coverage', function () {
    $legacy = AlgorithmDiagnostics::research(['status' => 'evaluated', 'coverage' => 0.4], 'random_forest', 'outcome');
    $failed = AlgorithmDiagnostics::research(['status' => 'failed', 'coverage' => 0], 'decision_tree', 'action');

    expect($legacy['parameters'])->toBe([])
        ->and($legacy['validation']['metrics']['coverage']['value'])->toBe(0.4)
        ->and($failed['validation']['metrics']['coverage']['value'])->toBeNull();
});
