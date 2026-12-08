<?php

use App\Domain\Intelligence\AlgorithmDiagnostics;
use App\Domain\Intelligence\AlgorithmRegistry;
use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\ProductionTargetSelector;
use App\Domain\Intelligence\ResearchTournament;
use App\Domain\Intelligence\TournamentShadow;
use App\Domain\Intelligence\WeightedKnnDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\IntelligenceFixtures;
use Tests\Support\RegisteredResearchTree;

beforeEach(function () {
    $root = sys_get_temp_dir().'/trademinator-registry-'.Str::uuid7();
    config(['research.path' => $root.'/research', 'intelligence.path' => $root.'/models']);
    $this->travelTo('2024-01-01 02:05:00 UTC');
});

afterEach(function () {
    File::deleteDirectory(dirname(config('research.path')));
});

it('exposes four built in learners and only approves weighted KNN for production', function () {
    $registry = AlgorithmRegistry::current();
    $metadata = $registry->describe(config('intelligence'));
    expect($registry->researchIds('outcome'))->toBe(ResearchTournament::CANDIDATES)
        ->and($registry->researchIds('action'))->toBe(ResearchTournament::CANDIDATES)
        ->and($metadata['weighted_knn']['production']['approved_targets'])->toBe(['outcome', 'action'])
        ->and($metadata['random_forest']['production']['approved_targets'])->toBe([])
        ->and($metadata['decision_tree']['research']['parameters']['max_height']['value'])->toBe(8)
        ->and($metadata['neural_network']['research']['validation']['action']['minimum_folds'])->toBe(3);
    $this->artisan('trademinator:algorithms')->expectsOutputToContain('Weighted KNN')->assertSuccessful();
    $this->artisan('trademinator:algorithms', ['--json' => true])->expectsOutputToContain('shadow_format')->assertSuccessful();
});

it('rejects duplicate and invalid registration rather than allowing replacement of an approved identity', function () {
    expect(fn () => new AlgorithmRegistry([WeightedKnnDefinition::class]))->toThrow(InvalidArgumentException::class, 'duplicate')
        ->and(fn () => new AlgorithmRegistry([stdClass::class]))->toThrow(InvalidArgumentException::class, 'Invalid algorithm definition');
});

it('discovers and evaluates an added target-specific learner without modifying the tournament or authorizing production', function () {
    config(['intelligence.algorithm_definitions' => [RegisteredResearchTree::class]]);
    $registry = AlgorithmRegistry::current();
    expect($registry->researchIds('action'))->toContain('fixture_action_tree')
        ->and($registry->researchIds('outcome'))->not->toContain('fixture_action_tree')
        ->and($registry->supportsProduction('action', 'fixture_action_tree'))->toBeFalse()
        ->and(AlgorithmDiagnostics::label('fixture_action_tree'))->toBe('Fixture Action Tree');
    expect(fn () => $registry->research('fixture_action_tree', 'outcome'))->toThrow(InvalidArgumentException::class);
    $manifest = IntelligenceFixtures::snapshot(120);
    $report = app(ResearchTournament::class)->run($manifest['dataset_id'], 110);
    expect($report['tasks']['outcome']['candidates'])->not->toHaveKey('fixture_action_tree');
    $candidate = $report['tasks']['action']['candidates']['fixture_action_tree'];
    expect($candidate['status'])->toBe('evaluated')
        ->and($candidate['diagnostics']['learner_policy'])->toBe('fixture-action-tree-v1')
        ->and($candidate['diagnostics']['parameters']['max_height']['value'])->toBe(3);
    expect(fn () => app(ResearchTournament::class)->evaluateCandidatePublic([], [], 'action', ['buy', 'hodl', 'sell'], 'fixture_action_tree', [], 'obsolete'))
        ->toThrow(InvalidArgumentException::class, 'policy changed');
    config(['intelligence.targets.action.algorithm' => 'fixture_action_tree']);
    expect(fn () => app(ProductionTargetSelector::class)->forTraining())->toThrow(InvalidArgumentException::class, 'Unsupported production algorithm');
    expect(fn () => app(IntelligenceTrainer::class)->train($manifest['dataset_id']))->toThrow(InvalidArgumentException::class);
    $this->assertDatabaseEmpty('intelligence_heads');
    $this->assertDatabaseEmpty('intelligence_models');
});

it('publishes and predicts a registered shadow learner with its own identity and persistence contract', function () {
    config(['intelligence.algorithm_definitions' => [RegisteredResearchTree::class]]);
    $manifest = IntelligenceFixtures::snapshot(120);
    $id = $manifest['dataset_id'];
    DB::table('intelligence_tournaments')->insert([
        'dataset_id' => $id, 'market_key' => ModelStore::marketKey('kraken', 'BTC/USD', '1m'),
        'report' => json_encode(['version' => ResearchTournament::VERSION, 'tasks' => [
            'action' => ['research_leader' => 'fixture_action_tree', 'candidates' => [
                'fixture_action_tree' => ['eligible' => true, 'diagnostics' => ['learner_policy' => 'fixture-action-tree-v1']],
            ]],
        ]], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $service = app(TournamentShadow::class);
    $models = $service->publish($id);
    expect($models)->toHaveCount(1);
    $row = DB::table('tournament_shadow_models')->where('shadow_model_id', $models[0])->first();
    $meta = json_decode($row->metadata, true, flags: JSON_THROW_ON_ERROR);
    expect($meta['diagnostics']['learner_policy'])->toBe('fixture-action-tree-v1')
        ->and($meta['diagnostics']['shadow_format'])->toBe('rubix-estimator-shadow-v1');
    $this->travelTo('2024-01-01 02:08:00 UTC');
    IntelligenceFixtures::feature(127, 0.0);
    expect($service->predict($models[0]))->not->toBeNull();
    $this->assertDatabaseCount('tournament_shadow_predictions', 1);
    config(['intelligence.algorithm_definitions' => []]);
    $this->travelTo('2024-01-01 02:09:00 UTC');
    IntelligenceFixtures::feature(128, 0.0);
    expect($service->predict($models[0]))->toBeNull();
    $this->assertDatabaseCount('tournament_shadow_predictions', 1);
    $this->assertDatabaseEmpty('market_signals');
    $this->assertDatabaseEmpty('intelligence_heads');
});
