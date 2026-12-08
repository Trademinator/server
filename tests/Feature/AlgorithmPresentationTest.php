<?php

use App\Domain\Features\FeatureEngine;
use App\Domain\Intelligence\AlgorithmDiagnostics;
use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\ResearchAlgorithmParameters;
use App\Domain\Intelligence\ResearchTournament;
use App\Domain\Research\FeatureSchema;
use App\Models\Exchange;
use App\Models\Market;
use App\Models\MarketFeed;
use App\Models\MarketSubscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function algorithmPresentationReport(string $family = 'production'): array
{
    $targets = [];
    foreach (['outcome' => 'random_forest', 'action' => 'neural_network'] as $target => $algorithm) {
        $parameters = ResearchAlgorithmParameters::parameters($algorithm, 100);
        $validation = [
            'status' => 'evaluated', 'primary_metric' => 'accuracy',
            'metrics' => ['accuracy' => AlgorithmDiagnostics::metric('Validation accuracy', 'percent', 0.8)],
            'thresholds' => ['min_accuracy' => AlgorithmDiagnostics::metric('Minimum accuracy', 'percent', 0.7)],
        ];
        $statistics = $algorithm === 'random_forest'
            ? ['feature_importances' => ['label' => 'Feature importance', 'format' => 'number_list', 'value' => [0.75]]]
            : ['last_loss' => AlgorithmDiagnostics::metric('Last recorded training loss', 'number', 0.04)];
        $targets[$target] = [
            'status' => 'ready', 'reason' => 'validated',
            'algorithmic' => [
                'algorithm' => $algorithm, 'status' => 'ready', 'reason' => 'validated',
                // Deliberately stale legacy field: the UI must never use this for a different learner.
                'k' => 9876,
                'diagnostics' => AlgorithmDiagnostics::snapshot($algorithm, $target, $family, 'recorded',
                    $parameters, ['strategy' => 'fixed_parameters', 'ranges' => []], $validation, $statistics),
            ],
        ];
    }

    return [...$targets,
        'status' => 'ready', 'reason' => 'validated',
        'exchange' => 'kraken', 'symbol' => 'BTC/USD', 'period' => '1m',
        'validation_version' => IntelligenceTrainer::VERSION,
        'feature_version' => FeatureEngine::VERSION, 'rubix_ml_major' => \Rubix\ML\VERSION,
        'trained_as_of_ms' => now()->getTimestampMs(), 'keys' => FeatureSchema::keys('core'),
        'training_data' => ['schema' => 'core'], 'label_definition' => ['horizon' => 12],
        'k' => 9876, 'action_k' => 9876,
    ];
}

it('renders the recorded metadata and independent target names without displaying irrelevant KNN fields', function () {
    $report = algorithmPresentationReport();
    $view = $this->blade(
        '<x-intelligence-readiness :report="$report" /><x-algorithm-target-summary :report="$report" />'
        .'<x-algorithm-diagnostics :diagnostics="$report[\'outcome\'][\'algorithmic\'][\'diagnostics\']" :feature-keys="[\'candle.body\']" />'
        .'<x-algorithm-diagnostics :diagnostics="$report[\'action\'][\'algorithmic\'][\'diagnostics\']" />',
        ['report' => $report],
    );

    $view->assertSee('Outcome · Random Forest')
        ->assertSee('Action · Multilayer Perceptron')
        ->assertSee('Number of trees')
        ->assertSee('Hidden layer units')
        ->assertSee('Feature importance')
        ->assertSee('candle.body: 0.75')
        ->assertSee('Last recorded training loss')
        ->assertSee('Validation accuracy')
        ->assertSee('80.00%')
        ->assertSee('Minimum accuracy')
        ->assertSee('No') // forest balanced_sampling=false is a recorded value, not missing.
        ->assertDontSee('K (neighbors)')
        ->assertDontSee('Effective neighbors')
        ->assertDontSee('9876')
        ->assertDontSee('Outcome KNN')
        ->assertDontSee('Action KNN');
    expect(ModelStore::isReadyReport($report))->toBeFalse();
});

it('uses only recorded learner-specific prediction evidence and does not borrow today’s learner for journal history', function () {
    $report = algorithmPresentationReport();
    $signal = [
        'scoring' => ['outcome' => ['outcome' => 'bull', 'reason' => 'supported'],
            'action' => ['action' => 'buy', 'reason' => 'supported']],
        'outcome_knn' => ['effective_neighbors' => 9876],
        'algorithm_diagnostics' => [
            'outcome' => ['version' => AlgorithmDiagnostics::VERSION, 'target' => 'outcome',
                'algorithm' => 'random_forest', 'reason' => 'supported', 'metrics' => [
                    'vote_margin' => AlgorithmDiagnostics::metric('Vote margin', 'percent', 0.42),
                    'neighbors' => 9876,
                ]],
            'action' => ['version' => AlgorithmDiagnostics::VERSION, 'target' => 'action',
                'algorithm' => 'neural_network', 'reason' => 'supported', 'metrics' => [
                    'confidence' => 0.8,
                ]],
        ],
    ];

    $this->blade('<x-algorithm-prediction-evidence :signal="$signal" :report="$report" show-thresholds />', compact('signal', 'report'))
        ->assertSee('Vote margin: 42.00%')->assertSee('Multilayer Perceptron')
        ->assertDontSee('Effective neighbors')->assertDontSee('9876')->assertDontSee('Minimum effective neighbors');

    $legacy = ['action_knn' => ['action' => 'buy', 'effective_neighbors' => 12.5, 'confidence' => 0.8]];
    $this->blade('<x-algorithm-prediction-evidence :signal="$signal" />', ['signal' => $legacy])
        ->assertSee('Action · Weighted KNN')->assertSee('Effective neighbors: 12.5')->assertDontSee('Random Forest');
});

it('renders distinct algorithms on market and owner reports and only actual research candidates in the chart selector', function () {
    $this->freezeTime();
    $user = User::factory()->create();
    config(['operations.owner_uuid' => $user->user_id]);
    $this->withSession(['auth.password_confirmed_at' => time()]);
    $exchange = Exchange::query()->create(['name' => 'Kraken', 'class' => 'kraken', 'config' => '{}']);
    $market = Market::query()->create(['exchange_id' => $exchange->exchange_id, 'symbol' => 'BTC/USD', 'tick_size' => '0.01']);
    MarketFeed::query()->create(['market_id' => $market->market_id, 'selected_period' => '1m', 'status' => 'active']);
    $subscription = MarketSubscription::query()->create(['user_id' => $user->user_id, 'market_id' => $market->market_id, 'active' => true]);
    $model = (string) Str::uuid7();
    $dataset = (string) Str::uuid7();
    $key = ModelStore::marketKey('kraken', 'BTC/USD', '1m');
    $report = [...algorithmPresentationReport(), 'model_id' => $model, 'dataset_id' => $dataset];
    DB::table('research_datasets')->insert(['dataset_id' => $dataset, 'manifest' => '{}', 'created_at' => now()]);
    DB::table('intelligence_models')->insert([
        'model_id' => $model, 'dataset_id' => $dataset, 'market_key' => $key, 'status' => 'ready',
        'sha256' => str_repeat('a', 64), 'report' => json_encode($report, JSON_THROW_ON_ERROR), 'created_at' => now(),
    ]);
    DB::table('intelligence_heads')->insert(['market_key' => $key, 'model_id' => $model, 'updated_at' => now()]);
    $research = algorithmPresentationReport('research');
    DB::table('intelligence_tournaments')->insert([
        'dataset_id' => $dataset, 'market_key' => $key,
        'report' => json_encode(['version' => ResearchTournament::VERSION, 'tasks' => [
            'outcome' => ['research_leader' => 'random_forest', 'candidates' => ['random_forest' => [
                'status' => 'evaluated', 'eligible' => true, 'diagnostics' => $research['outcome']['algorithmic']['diagnostics'],
            ]]],
            'action' => ['research_leader' => 'neural_network', 'candidates' => ['neural_network' => [
                'status' => 'evaluated', 'eligible' => true, 'diagnostics' => $research['action']['algorithmic']['diagnostics'],
            ]]],
        ]], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->actingAs($user);
    $this->get(route('markets.intelligence', $subscription->getKey()))->assertOk()
        ->assertSee('Outcome · Random Forest')->assertSee('Hidden layer units')
        ->assertSee('Production: Unavailable')->assertSee('Training requirements are unavailable')
        ->assertDontSee('Outcome K selection requirements')->assertDontSee('K (neighbors)');
    $this->get(route('owner.intelligence'))->assertOk()->assertSee('Outcome · Random Forest')
        ->assertSee('Action · Multilayer Perceptron')->assertDontSee('K (neighbors)');
    $this->get(route('owner.intelligence.show', $model))->assertOk()->assertSee('Number of trees')->assertSee('Hidden layer units')
        ->assertDontSee('K (neighbors)');
    $this->get(route('owner.evaluations.index'))->assertOk()->assertSee('Validation accuracy')->assertSee('Random Forest')
        ->assertDontSee('K (neighbors)');
    $this->get(route('owner.evaluations.show', $model))->assertOk()->assertSee('Selected model (Outcome · Random Forest / Action · Multilayer Perceptron)')
        ->assertSee('value="random_forest"', false)->assertSee('value="neural_network"', false)
        ->assertDontSee('value="weighted_knn"', false)->assertDontSee('K (neighbors)');
    $this->get('/dashboard')->assertOk()->assertSee('Outcome · Random Forest')->assertSee('Action · Multilayer Perceptron');
});
