<?php

use App\Domain\Features\FeatureEngine;
use App\Domain\Intelligence\AlgorithmRegistry;
use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\ResearchTournament;
use App\Models\ClientApiKey;
use App\Models\Exchange;
use App\Models\Market;
use App\Models\MarketFeed;
use App\Models\MarketSignal;
use App\Models\MarketSubscription;
use App\Models\Ticker;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Rubix\ML\Classifiers\ClassificationTree;
use Rubix\ML\Classifiers\MultilayerPerceptron;
use Rubix\ML\Classifiers\RandomForest;
use Rubix\ML\Datasets\Labeled;
use Rubix\ML\NeuralNet\ActivationFunctions\ReLU;
use Rubix\ML\NeuralNet\Layers\Activation;
use Rubix\ML\NeuralNet\Layers\Dense;
use Tests\Support\IntelligenceFixtures;
use Tests\Support\RegisteredResearchTree;

beforeEach(function () {
    $this->travelTo('2026-10-19 06:00:00 UTC');
    config(['client.enabled' => true, 'intelligence.path' => sys_get_temp_dir().'/m4-api-'.Str::uuid()]);
});
afterEach(function () {
    File::deleteDirectory(config('intelligence.path'));
});

function m4ReplayAccount(): array
{
    $user = User::factory()->create();
    $secret = 'tmk_'.Str::random(43);
    ClientApiKey::query()->create(['user_id' => $user->getKey(), 'label' => 'm4', 'prefix' => substr($secret, 0, 12), 'secret_hash' => hash('sha256', $secret)]);
    $exchange = Exchange::query()->firstOrCreate(['class' => 'bitso'], ['name' => 'Bitso', 'config' => '{}']);
    $market = Market::query()->firstOrCreate(['exchange_id' => $exchange->getKey(), 'symbol' => 'BTC/USD'], ['tick_size' => '1']);
    $sub = MarketSubscription::query()->create(['user_id' => $user->getKey(), 'market_id' => $market->getKey(), 'active' => true]);

    return [$secret, $sub];
}
function m4ReplayModel(string $algorithm = 'decision_tree', string $symbol = 'BTC/USD', string $task = 'action'): string
{
    $samples = [];
    $labels = [];
    $training = [];
    for ($i = 0; $i < 20; $i++) {
        $value = $i < 10 ? 0.0 : 1.0;
        $label = $task === 'outcome' ? ($i < 10 ? 'bear' : 'bull') : ($i < 10 ? 'sell' : 'buy');
        $samples[] = [$value];
        $labels[] = $label;
        $training[] = ['vector' => [$value], 'label' => $label, 'decision_at_ms' => 1000 + $i, 'label_available_at_ms' => 2000 + $i];
    }
    $estimator = match ($algorithm) {
        'decision_tree' => new ClassificationTree(3, 2),'random_forest' => new RandomForest(new ClassificationTree(3, 2), 3, 0.8, false),default => null
    };
    $estimator?->train(new Labeled($samples, $labels));
    $id = (string) Str::uuid();
    $dataset = (string) Str::uuid();
    $blob = serialize(['algorithm' => $algorithm, 'task' => $task, 'keys' => ['candle.direction'], 'training' => $training, 'estimator' => $estimator, 'k' => 5]);
    File::ensureDirectoryExists(config('intelligence.path'));
    file_put_contents(config('intelligence.path').'/shadow-'.$id.'.model', $blob);
    DB::table('research_datasets')->insert(['dataset_id' => $dataset, 'manifest' => '{}', 'created_at' => now()]);
    DB::table('tournament_shadow_models')->insert(['shadow_model_id' => $id, 'dataset_id' => $dataset, 'market_key' => ModelStore::marketKey('bitso', $symbol, '1m'),
        'task' => $task, 'algorithm' => $algorithm, 'version' => ResearchTournament::VERSION, 'sha256' => hash('sha256', $blob), 'trained_until_ms' => 60000,
        'published_at_ms' => 120000, 'metadata' => '{}', 'created_at' => now(), 'updated_at' => now()]);

    return $id;
}
function m4ReplayInput(string $id): array
{
    return ['source_exchange' => 'binance', 'model_exchange' => 'bitso', 'period' => '1m', 'model_id' => $id, 'family' => 'shadow', 'intelligence' => 'historical', 'decision_at_ms' => 240000,
        'candles' => [[120000, '100', '102', '99', '101', '10'], [180000, '101', '103', '100', '102', '10']]];
}
it('requires authentication and hides other subscribers replay data', function () {
    [$token,$sub] = m4ReplayAccount();
    [$otherToken] = m4ReplayAccount();
    $path = '/api/v1/client/markets/'.$sub->getKey().'/replay/models?model_exchange=bitso&period=1m';
    $this->getJson($path)->assertUnauthorized();
    $this->withToken($otherToken)->getJson($path)->assertNotFound();
    $this->withToken($token)->getJson($path)->assertOk()->assertJsonPath('models', []);
});
it('runs supplied OHLCV inference across exchanges without production writes', function (string $algorithm) {
    [$token,$sub] = m4ReplayAccount();
    $id = m4ReplayModel($algorithm);
    $path = '/api/v1/client/markets/'.$sub->getKey().'/replay/infer';
    $input = m4ReplayInput($id);
    $this->withToken($token)->postJson($path, $input)->assertOk()->assertJsonPath('signal.action', 'buy')->assertJsonPath('provenance.out_of_sample', true)->assertJsonPath('provenance.source_exchange', 'binance');
    $input['candles'][1] = [180000, '101', '102', '98', '99', '10'];
    $this->postJson($path, $input)->assertOk()->assertJsonPath('signal.action', 'sell');
    foreach (['market_features', 'market_signals', 'intelligence_heads', 'tournament_shadow_predictions'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
})->with(['decision_tree', 'random_forest', 'weighted_knn']);

it('keeps standalone Outcome replay confidence informational while Action abstains', function () {
    [$token, $sub] = m4ReplayAccount();
    $id = m4ReplayModel(task: 'outcome');
    $path = '/api/v1/client/markets/'.$sub->getKey().'/replay/infer';

    $response = $this->withToken($token)->postJson($path, m4ReplayInput($id));

    $response->assertOk()->assertJsonPath('signal.action', 'hodl')
        ->assertJsonPath('signal.reason', 'outcome_only_requires_action')
        ->assertJsonPath('signal.confidence', 0)
        ->assertJsonPath('signal.scoring.version', 'action-only-v1')
        ->assertJsonPath('signal.scoring.decision_mode', 'abstaining')
        ->assertJsonPath('signal.scoring.outcome.outcome', 'bull')
        ->assertJsonPath('signal.scoring.outcome.reason', 'supported')
        ->assertJsonPath('signal.scoring.outcome.confidence', 1);
    $this->assertDatabaseEmpty('market_signals');
    $this->assertDatabaseEmpty('intelligence_heads');
});

it('rejects future models historically and labels current replay', function () {
    [$token,$sub] = m4ReplayAccount();
    $id = m4ReplayModel();
    DB::table('tournament_shadow_models')->where('shadow_model_id', $id)->update(['published_at_ms' => 300000, 'trained_until_ms' => 270000]);
    $path = '/api/v1/client/markets/'.$sub->getKey().'/replay/infer';
    $input = m4ReplayInput($id);
    $this->withToken($token)->postJson($path, $input)->assertUnprocessable()->assertJsonValidationErrors('model_id');
    $input['intelligence'] = 'current';
    $this->postJson($path, $input)->assertOk()->assertJsonPath('provenance.out_of_sample', false)->assertJsonPath('provenance.current_model_on_historical_data', true)->assertJsonPath('signal.action', 'buy');
});
it('rejects incomplete unordered gapped and invalid candles', function (string $case) {
    [$token,$sub] = m4ReplayAccount();
    $input = m4ReplayInput(m4ReplayModel());
    if ($case === 'future') {
        $input['candles'][1][0] = 240000;
    }if ($case === 'duplicate') {
        $input['candles'][1][0] = 120000;
    }if ($case === 'gap') {
        $input['candles'][0][0] = 60000;
    }
    if ($case === 'bounds') {
        $input['candles'][1][2] = '1';
    }if ($case === 'partial') {
        $input['decision_at_ms'] = 239999;
    }
    $this->withToken($token)->postJson('/api/v1/client/markets/'.$sub->getKey().'/replay/infer', $input)->assertUnprocessable();
    $this->assertDatabaseCount('market_signals', 0);
})->with(['future', 'duplicate', 'gap', 'bounds', 'partial']);
it('rejects a model for another symbol', function () {
    [$token,$sub] = m4ReplayAccount();
    $id = m4ReplayModel(symbol: 'ETH/USD');
    $this->withToken($token)->postJson('/api/v1/client/markets/'.$sub->getKey().'/replay/infer', m4ReplayInput($id))->assertNotFound();
});
it('exports closed OHLCV with pagination and gap provenance', function () {
    [$token,$sub] = m4ReplayAccount();
    foreach ([60000, 120000, 240000] as $t) {
        Ticker::query()->create(['exchange' => 'binance', 'symbol' => 'BTC/USD', 'period' => '1m', 'microtimestamp' => $t, 'payload' => json_encode(['microtimestamp' => $t, 'open' => '100', 'high' => '102', 'low' => '99', 'close' => '101', 'volume' => '10'])]);
    }
    $path = '/api/v1/client/markets/'.$sub->getKey().'/replay/history?source_exchange=binance&period=1m&from_ms=60000&to_ms=300000&limit=1';
    $this->withToken($token)->getJson($path)->assertOk()->assertJsonCount(1, 'candles')->assertJsonPath('next_from_ms', 120000);
    $this->getJson(str_replace('from_ms=60000', 'from_ms=180000', $path))->assertOk()->assertJsonPath('gaps.0.from_ms', 180000)->assertJsonPath('gaps.0.to_ms', 240000)->assertJsonPath('execution_detail', 'ohlcv_approximate');
});

it('uses the frozen neural network estimator for supplied candles', function () {
    [$token,$sub] = m4ReplayAccount();
    $id = m4ReplayModel();
    set_error_handler(static fn (int $level, string $message): bool => $level === E_USER_WARNING && str_contains($message, 'Tensor C extension is not loaded'));
    try {
        $network = new MultilayerPerceptron([new Dense(4), new Activation(new ReLU)], batchSize: 4, epochs: 2, window: 1);
        $network->train(new Labeled([[0.0], [0.0], [1.0], [1.0]], ['sell', 'sell', 'buy', 'buy']));
    } finally {
        restore_error_handler();
    }
    $blob = serialize(['algorithm' => 'neural_network', 'task' => 'action', 'keys' => ['candle.direction'], 'training' => [], 'estimator' => $network, 'k' => 5]);
    file_put_contents(config('intelligence.path').'/shadow-'.$id.'.model', $blob);
    DB::table('tournament_shadow_models')->where('shadow_model_id', $id)->update(['algorithm' => 'neural_network', 'sha256' => hash('sha256', $blob)]);
    $result = $this->withToken($token)->postJson('/api/v1/client/markets/'.$sub->getKey().'/replay/infer', m4ReplayInput($id))->assertOk()->assertJsonPath('signal.algorithm', 'neural_network')->json();
    expect(array_sum($result['signal']['votes']))->toBeGreaterThan(0.99)->toBeLessThan(1.01);
    expect($result['signal']['action'])->toBeIn(['buy', 'sell', 'hodl']);
});

it('loads pinned production models with streamed knowledge and reuses production inference', function () {
    [$token,$sub] = m4ReplayAccount();
    $this->travelTo('2024-01-01 04:10:00 UTC');
    config(['research.path' => config('intelligence.path').'/research']);
    $manifest = IntelligenceFixtures::snapshot();
    $report = app(IntelligenceTrainer::class)->train($manifest['dataset_id']);
    $model = app(ModelStore::class)->forPrediction($report['model_id']);
    expect($model)->not->toHaveKey('knowledge');
    $input = m4ReplayInput($report['model_id']);
    $input['family'] = 'production';
    $input['model_exchange'] = 'kraken';
    $input['intelligence'] = 'current';
    $this->withToken($token)->postJson('/api/v1/client/markets/'.$sub->getKey().'/replay/infer', $input)->assertOk()->assertJsonPath('signal.model_id', $report['model_id'])->assertJsonPath('provenance.out_of_sample', false);
    $this->assertDatabaseCount('market_signals', 0);
});

it('preserves the version-one replay response for a registry-era shadow artifact and rejects an incompatible policy', function () {
    [$token, $sub] = m4ReplayAccount();
    $id = m4ReplayModel('decision_tree');
    $path = '/api/v1/client/markets/'.$sub->getKey().'/replay/infer';
    $legacy = $this->withToken($token)->postJson($path, m4ReplayInput($id))->assertOk()->json('signal');
    $file = config('intelligence.path').'/shadow-'.$id.'.model';
    $state = unserialize(file_get_contents($file));
    $definition = AlgorithmRegistry::current()->research('decision_tree', 'action');
    $state['learner_policy'] = $definition->researchPolicy();
    $state['shadow_format'] = $definition->shadowFormat();
    $bytes = serialize($state);
    file_put_contents($file, $bytes);
    DB::table('tournament_shadow_models')->where('shadow_model_id', $id)->update(['sha256' => hash('sha256', $bytes)]);
    expect($this->postJson($path, m4ReplayInput($id))->assertOk()->json('signal'))->toBe($legacy);
    $state['learner_policy'] = 'obsolete-policy';
    $bytes = serialize($state);
    file_put_contents($file, $bytes);
    DB::table('tournament_shadow_models')->where('shadow_model_id', $id)->update(['sha256' => hash('sha256', $bytes)]);
    $this->postJson($path, m4ReplayInput($id))->assertConflict()
        ->assertJsonPath('code', 'model_unavailable')->assertJsonPath('reason', 'shadow_artifact_incompatible')
        ->assertJsonMissingPath('signal');
    $this->assertDatabaseEmpty('market_signals');
    $this->assertDatabaseEmpty('intelligence_heads');
});

it('fails closed when replay references an unregistered shadow learner or a missing shadow artifact', function (string $case) {
    [$token, $sub] = m4ReplayAccount();
    $id = m4ReplayModel();
    if ($case === 'unregistered') {
        DB::table('tournament_shadow_models')->where('shadow_model_id', $id)->update(['algorithm' => 'unknown_learner']);
    } else {
        unlink(config('intelligence.path').'/shadow-'.$id.'.model');
    }
    $this->withToken($token)->postJson('/api/v1/client/markets/'.$sub->getKey().'/replay/infer', m4ReplayInput($id))
        ->assertConflict()->assertJsonPath('code', 'model_unavailable')
        ->assertJsonPath('reason', $case === 'unregistered' ? 'unsupported_shadow_algorithm' : 'model_artifact_missing')
        ->assertJsonMissingPath('signal');
    $this->assertDatabaseEmpty('market_signals');
})->with(['unregistered', 'missing']);

it('replays a newly registered Action shadow learner without requiring a hardcoded algorithm branch', function () {
    config(['intelligence.algorithm_definitions' => [RegisteredResearchTree::class]]);
    [$token, $sub] = m4ReplayAccount();
    $id = m4ReplayModel('decision_tree');
    $file = config('intelligence.path').'/shadow-'.$id.'.model';
    $state = unserialize(file_get_contents($file));
    $definition = AlgorithmRegistry::current()->research('fixture_action_tree', 'action');
    $state['algorithm'] = $definition->id();
    $state['learner_policy'] = $definition->researchPolicy();
    $state['shadow_format'] = $definition->shadowFormat();
    $bytes = serialize($state);
    file_put_contents($file, $bytes);
    DB::table('tournament_shadow_models')->where('shadow_model_id', $id)->update([
        'algorithm' => $definition->id(), 'sha256' => hash('sha256', $bytes),
    ]);
    $this->withToken($token)->postJson('/api/v1/client/markets/'.$sub->getKey().'/replay/infer', m4ReplayInput($id))
        ->assertOk()->assertJsonPath('signal.algorithm', 'fixture_action_tree')->assertJsonPath('signal.action', 'buy')
        ->assertJsonPath('api_version', 1);
    $this->assertDatabaseEmpty('intelligence_heads');
    $this->assertDatabaseEmpty('market_signals');
});

it('pins a single hypothetical Action candle to a private replay without publishing it', function () {
    [$token, $sub] = m4ReplayAccount();
    [$other, $foreign] = m4ReplayAccount();
    $this->travelTo('2026-10-19 06:00:20 UTC');
    $at = now()->getTimestampMs() - 20000;
    $id = m4ReplayModel();
    $input = m4ReplayInput($id);
    $input['decision_at_ms'] = $at;
    $input['intelligence'] = 'current';
    $input['candles'] = [];
    foreach (range(40, 1) as $i) {
        $input['candles'][] = [$at - 60000 * $i, '100', '102', '99', '101', '12'];
    }
    $base = '/api/v1/client/markets/'.$sub->getKey().'/replay/';
    $path = $base.'hypothetical';
    $this->postJson($path, [])->assertUnauthorized();
    $main = $this->withToken($token)->postJson($base.'infer', $input)->assertOk()
        ->assertJsonPath('signal.backup_context.supported', true)->json('signal');
    expect((float) $main['backup_context']['server_atr'])->toBeGreaterThan(0);
    $body = ['context_id' => $main['backup_context']['context_id'], 'model_id' => $id,
        'projected_at_ms' => $at + 40000, 'observed' => [$at, '101', '102', '100', '101', '10'],
        'elapsed_ms' => 20000, 'candle' => [$at, '101', '102', '98', '98', '20']];
    $this->withToken($other)->postJson($path, $body)->assertNotFound();
    $this->withToken($other)->postJson(str_replace($sub->getKey(), $foreign->getKey(), $path), $body)->assertConflict();
    $this->withToken($token)->postJson($path, $body + ['candles' => []])->assertUnprocessable();
    $this->postJson($path, ['model_id' => (string) Str::uuid()] + $body)->assertConflict();
    $this->postJson($path, ['candle' => [$at, '101', '101', '98', '98', '20']] + $body)->assertUnprocessable();
    $this->postJson($path, $body)->assertOk()->assertJsonPath('comparable', true)
        ->assertJsonPath('price', '98')->assertJsonPath('action', 'sell')->assertJsonPath('model_id', $id);
    $this->postJson($path, ['candle' => [$at, '101', '103', '100', '103', '20']] + $body)
        ->assertOk()->assertJsonPath('action', 'buy');
    $this->postJson($path, ['projected_at_ms' => $at + 42000, 'candle' => [$at, '101', '102', '98', '98', '21']] + $body)->assertConflict();
    $this->travelTo('2026-10-19 06:01:01 UTC');
    $this->postJson($path, $body)->assertConflict();
    foreach (['market_features', 'market_signals', 'intelligence_heads', 'tournament_shadow_predictions', 'tickers'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
});

it('returns 401, 404 and 409 for missing, foreign and inactive chart access', function (): void {
    [$secret, $subscription] = m4ReplayAccount();
    [$other] = m4ReplayAccount();
    $url = '/api/v1/client/markets/'.$subscription->getKey().'/chart?period=1m';
    $this->getJson($url)->assertUnauthorized();
    $this->withToken($other)->getJson($url)->assertNotFound();
    $subscription->update(['active' => false]);
    $this->withToken($secret)->getJson($url)->assertConflict();
});

it('returns 422 for invalid paging and 409 while waiting for the first winning period', function (): void {
    [$secret, $subscription] = m4ReplayAccount();
    $url = '/api/v1/client/markets/'.$subscription->getKey().'/chart';
    $this->withToken($secret)->getJson($url.'?count=301&before=-1&period=unknown')
        ->assertUnprocessable()->assertJsonValidationErrors(['count', 'before', 'period']);
    $this->withToken($secret)->getJson($url.'?period=1m')
        ->assertConflict()->assertJsonPath('code', 'waiting_for_winner');
});

it('pages only closed candles on the last winning period without consulting a different exchange', function (): void {
    [$secret, $subscription] = m4ReplayAccount();
    MarketSignal::query()->create([
        'market_id' => $subscription->market_id, 'snapshot_key' => hash('sha256', 'previous'),
        'period' => '1m', 'model_id' => (string) Str::uuid7(), 'decision_at_ms' => 180000,
        'recorded_at_ms' => 180000, 'is_change' => true, 'action' => 'buy', 'reason' => 'supported', 'payload' => [],
    ]);
    foreach ([60000, 120000, 240000, now()->getTimestampMs() - 1000] as $timestamp) {
        Ticker::query()->create([
            'exchange' => 'bitso', 'symbol' => 'BTC/USD', 'period' => '1m', 'microtimestamp' => $timestamp,
            'payload' => json_encode(['microtimestamp' => $timestamp, 'open' => '100', 'high' => '102', 'low' => '99',
                'close' => '101.000000001', 'volume' => '10']),
        ]);
    }
    $url = '/api/v1/client/markets/'.$subscription->getKey().'/chart';
    $this->withToken($secret)->getJson($url.'?period=4h')->assertConflict()->assertJsonPath('code', 'chart_period_changed');
    $this->withToken($secret)->getJson($url.'?period=1m&count=2&owner=1&exchange=binance')
        ->assertOk()->assertJsonPath('exchange', 'bitso')->assertJsonPath('owner', false)
        ->assertJsonPath('has_winner', false)->assertJsonPath('has_older', true)->assertJsonCount(2, 'candles')
        ->assertJsonPath('candles.0.0', 120000)->assertJsonPath('candles.1.4', '101.000000001');
    $this->withToken($secret)->getJson($url.'?period=1m&count=2&before=120000')
        ->assertOk()->assertJsonPath('has_older', false)->assertJsonCount(1, 'candles')->assertJsonPath('candles.0.0', 60000);
});

it('projects only stored indicators from the winning model for an owner key', function (): void {
    [$secret, $subscription] = m4ReplayAccount();
    $timestamp = 120000;
    $modelId = (string) Str::uuid7();
    $key = ModelStore::marketKey('bitso', 'BTC/USD', '1m');
    config(['research.path' => config('intelligence.path').'/research']);
    $manifest = IntelligenceFixtures::snapshot(exchange: 'bitso');
    $report = [
        'model_id' => $modelId, 'period' => '1m', 'feature_version' => FeatureEngine::VERSION,
        'training_data' => ['schema' => 'custom'], 'keys' => ['momentum.rsi_14'],
        'trained_as_of_ms' => now()->getTimestampMs() - 1000, 'rubix_ml_major' => \Rubix\ML\VERSION,
        'action' => ['status' => 'ready'], 'validation_version' => IntelligenceTrainer::VERSION,
    ];
    MarketFeed::query()->updateOrCreate(['market_id' => $subscription->market_id], ['selected_period' => '1m']);
    DB::table('intelligence_models')->insert([
        'model_id' => $modelId, 'dataset_id' => $manifest['dataset_id'], 'market_key' => $key,
        'status' => 'ready', 'sha256' => hash('sha256', 'test'), 'report' => json_encode($report), 'created_at' => now(),
    ]);
    DB::table('intelligence_heads')->insert(['market_key' => $key, 'model_id' => $modelId, 'updated_at' => now()]);
    Ticker::query()->create([
        'exchange' => 'bitso', 'symbol' => 'BTC/USD', 'period' => '1m', 'microtimestamp' => $timestamp,
        'payload' => json_encode(['microtimestamp' => $timestamp, 'open' => '100', 'high' => '102',
            'low' => '99', 'close' => '101', 'volume' => '10']),
    ]);
    DB::table('market_features')->insert([
        'feature_id' => (string) Str::uuid7(), 'exchange' => 'bitso', 'symbol' => 'BTC/USD', 'period' => '1m',
        'microtimestamp' => $timestamp, 'available_at_ms' => 180000, 'version' => FeatureEngine::VERSION,
        'payload' => json_encode(['indicators' => ['rsi(14)' => '52.5', 'cci(20)' => '10']]),
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $path = '/api/v1/client/markets/'.$subscription->getKey().'/chart?period=1m';
    $this->withToken($secret)->getJson('/api/v1/client/markets')->assertOk()
        ->assertJsonPath('markets.0.has_winner', true)->assertJsonPath('markets.0.chart_period', '1m');
    $this->withToken($secret)->getJson($path.'&owner=1')->assertOk()
        ->assertJsonPath('owner', false)->assertJsonPath('indicators', [])->assertJsonMissingPath('algorithm');
    config(['operations.owner_uuid' => $subscription->user_id]);
    $this->withToken($secret)->getJson($path)->assertOk()
        ->assertJsonPath('owner', true)->assertJsonCount(1, 'indicators')
        ->assertJsonPath('indicators.0.name', 'rsi(14)')->assertJsonPath('indicators.0.values.0', [120000, 52.5]);
});
