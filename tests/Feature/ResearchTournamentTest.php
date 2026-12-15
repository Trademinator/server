<?php

use App\Domain\Intelligence\ModelEvaluation;
use App\Domain\Intelligence\ResearchTournament;
use App\Domain\Intelligence\TournamentComparison;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\IntelligenceFixtures;

beforeEach(function () {
    $root = sys_get_temp_dir().'/rubix-tournament-'.Str::uuid7();
    config(['research.path' => $root.'/research', 'intelligence.path' => $root.'/models']);
});

afterEach(function () {
    File::deleteDirectory(dirname(config('research.path')));
});

it('evaluates the four Rubix candidates for Outcome and Action without changing published models', function () {
    $manifest = IntelligenceFixtures::snapshot(125);
    $report = app(ResearchTournament::class)->run($manifest['dataset_id'], 120);
    expect($report['status'])->toBe('research_only')
        ->and($report['tasks'])->toHaveKeys(['action', 'outcome'])
        ->and($report['tasks']['action']['candidates'])->toHaveKeys(ResearchTournament::CANDIDATES)
        ->and($report['tasks']['outcome']['candidates'])->toHaveKeys(ResearchTournament::CANDIDATES);
    foreach (['action', 'outcome'] as $task) {
        foreach (ResearchTournament::CANDIDATES as $candidate) {
            expect($report['tasks'][$task]['candidates'][$candidate]['status'])->toBe('evaluated', $task.' '.$candidate.' '.json_encode($report['tasks'][$task]['candidates'][$candidate]));
        }
    }
    foreach (['action', 'outcome'] as $task) {
        expect($report['tasks'][$task]['baseline'])->toHaveKeys(['majority_class', 'macro_f1', 'directional_precision']);
        foreach (ResearchTournament::CANDIDATES as $name) {
            $candidate = $report['tasks'][$task]['candidates'][$name];
            expect($candidate)->toHaveKeys(['folds', 'failed_gates', 'eligible', 'research_rank_score', 'calibration', 'walk_forward_baseline', 'baseline_margin', 'calibration_error'])
                ->and($candidate['calibration'])->toHaveCount(5)
                ->and($candidate['folds'])->toHaveCount(3);
            $diagnostics = $candidate['diagnostics'];
            expect($diagnostics['algorithm'])->toBe($name)
                ->and($diagnostics['target'])->toBe($task)
                ->and($diagnostics['optimization']['strategy'])->toBe('fixed_parameters')
                ->and($diagnostics['validation']['qualification']['validation_eligible'])->toBe($candidate['validation_eligible'])
                ->and($diagnostics['validation']['qualification']['thresholds']['minimum_mean_score']['value'])->toBe($task === 'outcome' ? 0.25 : 0.55)
                ->and($diagnostics['statistics']['prediction_ms']['value'])->toBeGreaterThanOrEqual(0);
            foreach ($candidate['folds'] as $fold) {
                expect($fold['diagnostics']['algorithm'])->toBe($name);
            }
            $parameters = $diagnostics['parameters'];
            if ($name === 'weighted_knn') {
                expect($parameters['k']['value'])->toBe(9);
            } else {
                expect($parameters)->not->toHaveKey('k');
            }
            if ($name === 'decision_tree') {
                expect($parameters['max_height']['value'])->toBe(8)
                    ->and($diagnostics['statistics']['leaf_count']['value'])->toBeGreaterThan(0);
            } elseif ($name === 'random_forest') {
                expect($parameters['trees']['value'])->toBe(12)
                    ->and($diagnostics['statistics']['feature_importances']['value'])->toHaveCount(1);
            } elseif ($name === 'neural_network') {
                expect($parameters['hidden_units']['value'])->toBe([12, 8])
                    ->and($parameters['epochs']['value'])->toBe(12);
            }
        }
    }
    $this->assertDatabaseCount('intelligence_models', 0);
    $this->assertDatabaseCount('intelligence_heads', 0);
    $this->assertDatabaseCount('intelligence_tournaments', 1);
    $stored = app(ModelEvaluation::class)->tournament($manifest['dataset_id']);
    expect($stored['feature_keys'])->toBe(['candle.body'])
        ->and($stored['tasks']['outcome']['candidates']['random_forest']['diagnostics']['parameters']['trees']['value'])->toBe(12);
});

it('isolates candidate training into bounded PHP subprocesses without changing published models', function () {
    $manifest = IntelligenceFixtures::snapshot(120);
    $report = app(ResearchTournament::class)->run($manifest['dataset_id'], 110, isolate: true);
    expect($report['tasks']['action']['candidates']['decision_tree']['status'])->toBe('evaluated', json_encode($report['tasks']['action']['candidates']['decision_tree']));
    expect($report['tasks']['action']['candidates']['decision_tree']['diagnostics']['source'])->toBe('recorded');
    foreach (['outcome', 'action'] as $target) {
        foreach (ResearchTournament::CANDIDATES as $algorithm) {
            $candidate = $report['tasks'][$target]['candidates'][$algorithm];
            expect($candidate['status'])->toBe('evaluated', $target.' '.$algorithm.' '.($candidate['reason'] ?? ''))
                ->and($candidate['split_sha256'])->toBe($report['tasks'][$target]['holdout_split_sha256'])
                ->and($candidate['diagnostics']['evaluator_version'])->toBe(ResearchTournament::VERSION);
        }
    }
    $this->assertDatabaseCount('intelligence_heads', 0);
});

it('limits scoring to the last 30 days and trains on older eligible history', function () {
    $manifest = IntelligenceFixtures::snapshot(240, period: '4h');
    $report = app(ResearchTournament::class)->run($manifest['dataset_id'], 120);

    expect($report['history_days'])->toBe(30)
        ->and($report['history_as_of_ms'])->toBe($manifest['as_of_ms'])
        ->and($report['history_from_ms'])->toBe(max(0, $manifest['as_of_ms'] - 30 * 86_400_000))
        ->and($report['sample_limit'])->toBe(120)
        ->and($report['training_policy'])->toBe(TournamentComparison::TRAINING_POLICY)
        ->and($report['tasks']['action']['train_rows'])->toBeGreaterThan(120)
        ->and($report['tasks']['action']['holdout_from_ms'])->toBeGreaterThanOrEqual($report['history_from_ms']);
});

it('reports insufficient research history without claiming measured evaluation results', function () {
    $result = app(ResearchTournament::class)->evaluateCandidatePublic([], [], 'outcome',
        ['super_bear', 'bear', 'neutral', 'bull', 'super_bull'], 'random_forest');

    expect($result['status'])->toBe('insufficient_history')
        ->and($result['diagnostics']['parameters']['trees']['value'])->toBe(12)
        ->and($result['diagnostics']['validation']['metrics']['coverage']['value'])->toBeNull()
        ->and($result['diagnostics']['statistics'])->toBe([]);
});
