<?php

use App\Domain\Features\FeatureEngine;
use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\KnowledgeWindow;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\SignalDecisionMatrix;
use App\Domain\Intelligence\WeightedKnn;
use App\Domain\Research\FeatureSchema;
use App\Models\MarketFeed;
use App\Models\MarketSignal;
use App\Models\MarketSubscription;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function latestReadinessSubscription(User $user, string $symbol = 'BTC/MXN'): MarketSubscription
{
    $market = MarketSignal::factory()->create([
        'period' => '4h', 'recorded_at_ms' => now()->subMinute()->getTimestampMs(),
    ])->market;
    $market->update(['symbol' => $symbol]);
    $market->exchange->update(['name' => 'Bitso', 'class' => 'bitso']);
    MarketFeed::query()->create(['market_id' => $market->getKey(), 'selected_period' => '4h', 'status' => 'ready']);

    return MarketSubscription::query()->create([
        'user_id' => $user->getKey(), 'market_id' => $market->getKey(), 'active' => true,
    ]);
}

function latestReadinessModel(MarketSubscription $subscription, array $overrides = [], bool $published = false,
    ?string $createdAt = null): array
{
    $market = $subscription->market;
    $dataset = (string) Str::uuid7();
    $model = (string) Str::uuid7();
    $key = ModelStore::marketKey($market->exchange->class, $market->symbol, '4h');
    $createdAt ??= now()->toDateTimeString();
    $report = array_replace_recursive([
        'model_id' => $model, 'dataset_id' => $dataset,
        'exchange' => $market->exchange->class, 'symbol' => $market->symbol, 'period' => '4h',
        'status' => 'abstaining', 'reason' => 'outcome_knn_unavailable',
        'feature_version' => FeatureEngine::VERSION, 'validation_version' => IntelligenceTrainer::VERSION,
        'rubix_ml_major' => \Rubix\ML\VERSION, 'keys' => FeatureSchema::keys('core'),
        'trained_as_of_ms' => now()->subHour()->getTimestampMs(),
        'settings' => config('intelligence.knn'), 'label_definition' => ['horizon' => 12],
        'k' => null, 'action_k' => null, 'knowledge_rows' => 7551,
        'selection' => ['candidates' => []], 'holdout' => ['eligible' => false, 'reason' => 'no_eligible_k'], 'patterns' => [],
        'training_data' => [
            'schema' => 'core', 'source_rows' => 7551, 'usable_rows' => 7551,
            'window' => KnowledgeWindow::trainingMetadata(now()->getTimestampMs()), 'skipped' => [],
        ],
        'outcome' => [
            'status' => 'abstaining', 'reason' => 'no_eligible_k', 'schema' => 'core',
            'algorithmic' => ['status' => 'abstaining', 'reason' => 'no_eligible_k',
                'holdout' => ['eligible' => false, 'reason' => 'no_eligible_k']],
        ],
        'action' => [
            'status' => 'ready', 'reason' => 'validated',
            'algorithmic' => ['status' => 'abstaining', 'reason' => 'no_eligible_k'],
            'human' => ['status' => 'validated', 'influence' => true],
        ],
    ], $overrides);
    DB::table('research_datasets')->insert(['dataset_id' => $dataset, 'manifest' => '{}', 'created_at' => $createdAt]);
    DB::table('intelligence_models')->insert([
        'model_id' => $model, 'dataset_id' => $dataset, 'market_key' => $key,
        'status' => $report['status'], 'sha256' => str_repeat('0', 64),
        'report' => json_encode($report, JSON_THROW_ON_ERROR), 'created_at' => $createdAt,
    ]);
    if ($published) {
        DB::table('intelligence_heads')->insert(['market_key' => $key, 'model_id' => $model, 'updated_at' => $createdAt]);
    }

    return $report;
}

it('shows the latest completed Action validation while an older published model remains available', function (string $surface) {
    $this->travelTo('2026-11-26 04:00:00 UTC');
    $user = User::factory()->create();
    $subscription = latestReadinessSubscription($user);
    $published = latestReadinessModel($subscription, [
        'trained_as_of_ms' => now()->subDays(30)->getTimestampMs(),
        'outcome' => ['status' => 'ready', 'reason' => 'validated'],
    ], published: true, createdAt: now()->subDays(30)->toDateTimeString());
    latestReadinessModel($subscription);
    $url = match ($surface) {
        'intelligence' => route('markets.intelligence', $subscription->getKey()),
        'dashboard' => route('dashboard'),
        'subscriptions' => route('markets.index'),
    };

    $this->actingAs($user)->get($url)->assertOk()
        ->assertSee('Action KNN: Ready via human-trained fallback')
        ->assertSee('Outcome KNN: Not ready — Tuning validation has not passed')
        ->assertSee('Production: Available');

    $this->assertDatabaseHas('intelligence_heads', ['model_id' => $published['model_id']]);
})->with(['intelligence', 'dashboard', 'subscriptions']);

it('shows completed training without a published head and never uses its signal as production', function () {
    $this->travelTo('2026-11-26 04:00:00 UTC');
    $user = User::factory()->create();
    $subscription = latestReadinessSubscription($user);
    $latest = latestReadinessModel($subscription);
    $decisionAt = now()->subHour()->getTimestampMs();
    MarketSignal::factory()->create([
        'market_id' => $subscription->market_id, 'period' => '4h',
        'model_id' => $latest['model_id'], 'decision_at_ms' => $decisionAt,
        'action' => 'buy', 'reason' => 'supported',
        'recorded_at_ms' => now()->getTimestampMs(),
        'payload' => [...WeightedKnn::abstain('supported'), 'action' => 'buy',
            'confidence' => 0.99, 'decision_at_ms' => $decisionAt, 'patterns' => []],
    ]);

    $this->actingAs($user)->get(route('markets.intelligence', $subscription->getKey()))->assertOk()
        ->assertViewHas('report', null)
        ->assertViewHas('trainingReport', fn (array $report): bool => $report['model_id'] === $latest['model_id']
            && $report['created_at'] === '2026-11-26 04:00:00')
        ->assertViewHas('progress', fn (array $progress): bool => $progress['holdout'] === null)
        ->assertSee($latest['model_id'])
        ->assertSee('no_eligible_k')->assertSee('7,551 retained examples')
        ->assertSee('Action KNN: Ready via human-trained fallback')
        ->assertSee('No model has been published.')
        ->assertSee('No model is published for production.')
        ->assertSee('Action<strong>WAITING</strong>', false)
        ->assertDontSee('Action<strong>BUY</strong>', false)
        ->assertDontSee('Training has not completed')
        ->assertDontSee('No model build recorded yet.')
        ->assertSee('Not evaluated: K selection must pass first.')
        ->assertDontSee('<dt>Outcome macro F1</dt>', false);

    $this->assertDatabaseEmpty('intelligence_heads');
});

it('preserves the healthy published signal and its thresholds when a newer training build abstains', function () {
    $this->travelTo('2026-11-26 04:00:00 UTC');
    $user = User::factory()->create();
    $subscription = latestReadinessSubscription($user);
    $published = latestReadinessModel($subscription, [
        'status' => 'ready', 'reason' => 'validated',
        'outcome' => ['status' => 'ready', 'reason' => 'validated'],
        'settings' => ['min_confidence' => 0.61],
    ], published: true, createdAt: now()->subDay()->toDateTimeString());
    $latest = latestReadinessModel($subscription, ['settings' => ['min_confidence' => 0.93]]);
    $decisionAt = now()->subHour()->getTimestampMs();
    MarketSignal::factory()->create([
        'market_id' => $subscription->market_id, 'period' => '4h',
        'model_id' => $published['model_id'], 'decision_at_ms' => $decisionAt,
        'action' => 'buy', 'reason' => 'supported',
        'recorded_at_ms' => now()->getTimestampMs(),
        'payload' => [...WeightedKnn::abstain('supported'), 'action' => 'buy',
            'confidence' => 0.71, 'effective_neighbors' => 15, 'decision_at_ms' => $decisionAt, 'patterns' => []],
    ]);

    $this->actingAs($user)->get(route('markets.intelligence', $subscription->getKey()))->assertOk()
        ->assertViewHas('report', fn (array $report): bool => $report['model_id'] === $published['model_id'])
        ->assertViewHas('trainingReport', fn (array $report): bool => $report['model_id'] === $latest['model_id'])
        ->assertSee('Published model parameters')->assertSee('61.00%')->assertSee('93.00%')
        ->assertSee('Production: Available')
        ->assertSee('Action<strong>BUY</strong>', false)->assertSee('71.0%')
        ->assertSee('Outcome KNN: Not ready — Tuning validation has not passed')
        ->assertSee('no_eligible_k');

    $this->assertDatabaseHas('intelligence_heads', ['model_id' => $published['model_id']]);
});

it('shows an Action recommendation with its own confidence when the Outcome forecast is unavailable', function (string $outcomeAlgorithm) {
    $this->travelTo('2026-11-26 04:00:00 UTC');
    $user = User::factory()->create();
    $subscription = latestReadinessSubscription($user);
    $published = latestReadinessModel($subscription, [
        'status' => 'ready', 'reason' => 'validated',
        'training_data' => ['action_rows' => 7400],
        'outcome' => ['algorithmic' => ['algorithm' => $outcomeAlgorithm]],
    ], published: true);
    $decisionAt = now()->subHour()->getTimestampMs();
    $action = ['action' => 'sell', 'reason' => 'supported', 'confidence' => 0.82];
    $outcome = ['outcome' => 'neutral', 'reason' => 'optional_outcome_unavailable', 'confidence' => 0.0];
    MarketSignal::factory()->create([
        'market_id' => $subscription->market_id, 'period' => '4h',
        'model_id' => $published['model_id'], 'decision_at_ms' => $decisionAt,
        'action' => 'sell', 'reason' => 'supported', 'recorded_at_ms' => now()->getTimestampMs(),
        'payload' => [...WeightedKnn::abstain('supported'), 'action' => 'sell',
            'confidence' => 0.82, 'decision_at_ms' => $decisionAt, 'patterns' => [],
            'scoring' => ['version' => SignalDecisionMatrix::VERSION, 'decision_mode' => 'action_only',
                'action' => $action, 'outcome' => $outcome]],
    ]);

    $this->actingAs($user)->get(route('markets.intelligence', $subscription->getKey()))->assertOk()
        ->assertViewHas('progress', fn (array $progress): bool => $progress['requirements_available']
            && $progress['target_requirements']['action']['required_for_trading'])
        ->assertSee('Production: Available')
        ->assertSee('Action<strong>SELL</strong>', false)
        ->assertSee('Action recommendation: <strong>SELL</strong>', false)
        ->assertSee('Action confidence<strong>82.0%</strong>', false)
        ->assertSee('Outcome forecast · informational<strong>Unavailable</strong>', false)
        ->assertSee('Action validation is ready.')
        ->assertSee('Finalized Action training rows')->assertSee('7,400 out of 375')
        ->assertDontSee('degraded mode')->assertDontSee('Action-only fallback result')
        ->assertDontSee('Decision matrix result');

    $this->get(route('dashboard', ['subscription' => $subscription->getKey()]))->assertOk()
        ->assertViewHas('details', fn (array $details): bool => $details['signal_fresh']
            && $details['signal']->action === 'sell'
            && str_contains($details['progress']['action'], 'Action validation is ready.'))
        ->assertSee('Production: Available')->assertSee('82.0%');
})->with(['weighted_knn', 'unsupported_optional_learner']);

it('identifies the Action validation failure when both targets are unavailable', function (string $surface) {
    $this->travelTo('2026-11-26 04:00:00 UTC');
    $user = User::factory()->create();
    $subscription = latestReadinessSubscription($user);
    latestReadinessModel($subscription, [
        'reason' => 'action_knn_unavailable',
        'outcome' => ['reason' => 'holdout_failed', 'algorithmic' => ['reason' => 'holdout_failed']],
        'action' => ['status' => 'abstaining', 'reason' => 'insufficient_directional_evidence',
            'algorithmic' => ['reason' => 'insufficient_directional_evidence'],
            'human' => ['status' => 'insufficient_candle_labels', 'influence' => false]],
    ], published: true);
    $url = $surface === 'intelligence' ? route('markets.intelligence', $subscription->getKey())
        : route('dashboard', ['subscription' => $subscription->getKey()]);
    $viewKey = $surface === 'intelligence' ? 'progress' : 'details';

    $this->actingAs($user)->get($url)->assertOk()
        ->assertViewHas($viewKey, function (array $value) use ($surface): bool {
            $progress = $surface === 'intelligence' ? $value : $value['progress'];

            return str_contains($progress['action'], 'too few finalized BUY/SELL opportunities');
        })
        ->assertSee('Production: Unavailable')
        ->assertSee('Insufficient directional evidence (<code>insufficient_directional_evidence</code>).', false)
        ->assertDontSee('Holdout failed (<code>holdout_failed</code>).', false);
})->with(['intelligence', 'dashboard']);

it('refreshes latest training counts within the dashboard cache lifetime without moving the published head', function () {
    $this->travelTo('2026-11-26 04:00:00 UTC');
    $user = User::factory()->create();
    $subscription = latestReadinessSubscription($user);
    $published = latestReadinessModel($subscription, [
        'trained_as_of_ms' => now()->subDays(30)->getTimestampMs(),
    ], published: true, createdAt: now()->subDays(30)->toDateTimeString());
    $first = latestReadinessModel($subscription, ['training_data' => ['usable_rows' => 7000]]);
    $url = route('dashboard', ['subscription' => $subscription->getKey()]);
    $this->actingAs($user)->get($url)->assertOk()
        ->assertViewHas('details', fn (array $details): bool => $details['training_report']['model_id'] === $first['model_id']
            && $details['progress']['source']['usable_rows'] === 7000);
    $this->travel(1)->seconds();
    $second = latestReadinessModel($subscription, ['training_data' => ['usable_rows' => 7551]]);

    $this->get($url)->assertOk()
        ->assertViewHas('details', fn (array $details): bool => $details['training_report']['model_id'] === $second['model_id']
            && $details['progress']['source']['usable_rows'] === 7551
            && $details['report']['model_id'] === $published['model_id'])
        ->assertViewHas('totals', ['followed' => 1, 'outcome' => 0, 'action' => 1, 'coingecko' => 0])
        ->assertSee($second['model_id'])->assertDontSee($first['model_id']);

    $this->assertDatabaseHas('intelligence_heads', ['model_id' => $published['model_id']]);
});

it('keeps latest training diagnostics within the active subscription access boundary', function () {
    $this->travelTo('2026-11-26 04:00:00 UTC');
    $user = User::factory()->create();
    $mine = latestReadinessSubscription($user);
    latestReadinessModel($mine);
    $private = latestReadinessSubscription(User::factory()->create(), 'PRIVATE/MXN');
    $privateReport = latestReadinessModel($private);

    $this->actingAs($user)->get(route('markets.intelligence', $private->getKey()))->assertNotFound();
    $this->get(route('dashboard'))->assertOk()
        ->assertViewHas('totals', ['followed' => 1, 'outcome' => 0, 'action' => 1, 'coingecko' => 0])
        ->assertDontSee($privateReport['model_id'])->assertDontSee('PRIVATE/MXN');
    $this->get(route('markets.index'))->assertOk()->assertDontSee('PRIVATE/MXN');
});

it('reuses latest reports for filtered owner cards selected details and all subscription totals', function () {
    $this->travelTo('2026-11-26 04:00:00 UTC');
    $owner = User::factory()->create();
    $other = User::factory()->create();
    config(['operations.owner_uuid' => $owner->getKey(), 'dashboard.page_size' => 2,
        'features.coingecko.enabled' => false]);
    $visible = latestReadinessSubscription($owner);
    $visible->forceFill(['created_at' => now()->subMinutes(4)])->save();
    $visibleReport = latestReadinessModel($visible);
    $unbuilt = latestReadinessSubscription($owner, 'SOL/MXN');
    $unbuilt->forceFill(['created_at' => now()->subMinutes(3)])->save();
    $selected = latestReadinessSubscription($other, 'ETH/USD');
    $selectedReport = latestReadinessModel($selected, [
        'status' => 'ready', 'reason' => 'validated',
        'outcome' => ['status' => 'ready', 'reason' => 'validated'],
    ]);
    MarketSubscription::query()->create([
        'user_id' => $other->getKey(), 'market_id' => $visible->market_id, 'active' => true,
    ]);
    $keys = [
        ModelStore::marketKey('bitso', 'BTC/MXN', '4h'),
        ModelStore::marketKey('bitso', 'SOL/MXN', '4h'),
        ModelStore::marketKey('bitso', 'ETH/USD', '4h'),
    ];
    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $response = $this->actingAs($owner)->get(route('dashboard', [
            'q' => 'mxn', 'scope' => 'all', 'subscription' => $selected->getKey(),
        ]));
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    $response->assertOk()
        ->assertViewHas('cards', fn (Collection $cards): bool => $cards->pluck('subscription.market.symbol')->all() === ['BTC/MXN', 'SOL/MXN']
            && $cards[0]['training_report']['model_id'] === $visibleReport['model_id']
            && $cards[1]['training_report'] === null)
        ->assertViewHas('details', fn (array $details): bool => $details['subscription']->getKey() === $selected->getKey()
            && $details['training_report']['model_id'] === $selectedReport['model_id'])
        ->assertViewHas('totals', ['followed' => 4, 'outcome' => 1, 'action' => 3, 'coingecko' => 0]);
    $lookups = collect($queries)->filter(fn (array $query): bool => str_contains($query['query'], 'intelligence_models')
        && str_contains($query['query'], 'report') && ! str_contains($query['query'], 'intelligence_heads'));
    $requested = $lookups->flatMap(fn (array $query): array => $query['bindings'])
        ->filter(fn (mixed $binding): bool => is_string($binding) && in_array($binding, $keys, true))->all();
    expect(array_count_values($requested))->toEqual(array_fill_keys($keys, 1));
});
