<?php

use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\MarketIntelligence;
use App\Domain\Intelligence\ModelPromotionPolicy;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\ResearchTournament;
use App\Domain\Intelligence\SignalJournal;
use App\Domain\Intelligence\TournamentShadow;
use App\Models\ClientApiKey;
use App\Models\Exchange;
use App\Models\Market;
use App\Models\MarketFeed;
use App\Models\MarketSubscription;
use App\Models\Ticker;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\FailingResearchTree;
use Tests\Support\IntelligenceFixtures;

beforeEach(function () {
    $root = sys_get_temp_dir().'/trademinator-m457-'.Str::uuid7();
    config([
        'research.path' => $root.'/research', 'intelligence.path' => $root.'/models',
        'intelligence.knn.min_train_size' => 36, 'intelligence.knn.test_size' => 12,
        'intelligence.knn.min_validation_rows' => 5, 'intelligence.knn.min_directional_predictions' => 1,
        'intelligence.patterns.enabled' => false, 'intelligence.horizon' => 2, 'intelligence.lookback' => 3,
        'intelligence.min_horizon_distance_observations' => 1,
        'intelligence.coingecko_insight.enabled' => false, 'lead_lag.enabled' => false,
        'human_training.enabled' => false, 'client.enabled' => true,
    ]);
    $this->travelTo('2024-01-01 04:05:00 UTC');
});

afterEach(function () {
    File::deleteDirectory(dirname(config('research.path')));
});

/** @return array<string, string> Immutable file digests for rollback assertions. */
function m457FileDigests(): array
{
    $files = [];
    foreach (File::files(config('intelligence.path')) as $file) {
        $files[$file->getFilename()] = hash_file('sha256', $file->getPathname());
    }
    ksort($files);

    return $files;
}

it('keeps actual mixed research learners and a failing candidate separate from a published production model and Client signal', function () {
    config(['intelligence.algorithm_definitions' => [FailingResearchTree::class]]);
    $user = User::factory()->create();
    config(['operations.owner_uuid' => $user->getKey()]);
    $exchange = Exchange::query()->create(['name' => 'Kraken', 'class' => 'kraken', 'config' => '{}']);
    $market = Market::query()->create(['exchange_id' => $exchange->getKey(), 'symbol' => 'BTC/USD', 'tick_size' => '0.01']);
    MarketFeed::query()->create(['market_id' => $market->getKey(), 'selected_period' => '1m', 'status' => 'active']);
    $subscription = MarketSubscription::query()->create(['user_id' => $user->getKey(), 'market_id' => $market->getKey(), 'active' => true]);
    $secret = 'tmk_'.Str::random(43);
    ClientApiKey::query()->create(['user_id' => $user->getKey(), 'label' => 'acceptance',
        'prefix' => substr($secret, 0, 12), 'secret_hash' => hash('sha256', $secret)]);

    $manifest = IntelligenceFixtures::snapshot();
    $datasetId = $manifest['dataset_id'];
    $report = app(IntelligenceTrainer::class)->train($datasetId);
    $modelId = $report['model_id'];
    expect($report['status'])->toBe('ready');
    IntelligenceFixtures::feature(243, 0.0);
    IntelligenceFixtures::feature(244, 0.0);
    $signal = app(SignalJournal::class)->record($market);
    expect($signal->model_id)->toBe($modelId)->and($signal->action)->toBe('buy');
    $before = $signal->fresh()->getAttributes();
    $head = DB::table('intelligence_heads')->first();
    $originalFiles = m457FileDigests();
    $clientPath = '/api/v1/client/markets/'.$subscription->getKey();
    $clientSignal = $this->withToken($secret)->getJson($clientPath)->assertOk()->json('market.signal');

    $tournament = app(ResearchTournament::class)->run($datasetId, 240);
    expect($tournament['status'])->toBe('research_only');
    foreach (['outcome', 'action'] as $target) {
        foreach (ResearchTournament::CANDIDATES as $algorithm) {
            expect($tournament['tasks'][$target]['candidates'][$algorithm]['status'])->toBe('evaluated');
        }
    }
    $failed = $tournament['tasks']['action']['candidates']['fixture_failing_tree'];
    expect($failed['status'])->toBe('failed')
        ->and($failed['eligible'])->toBeFalse()
        ->and($failed['diagnostics']['validation']['metrics']['coverage']['value'])->toBeNull()
        ->and($tournament['tasks']['action']['research_leader'])->not->toBe('fixture_failing_tree');

    // Exercise two independently eligible real research artifacts. Explicitly
    // select different eligible fixture candidates to cover mixed routing;
    // this is not a claim about the automatic winner on real markets.
    foreach (['outcome' => 'decision_tree', 'action' => 'weighted_knn'] as $target => $algorithm) {
        expect($tournament['tasks'][$target]['candidates'][$algorithm]['eligible'])->toBeTrue();
        $tournament['tasks'][$target]['research_leader'] = $algorithm;
    }
    DB::table('intelligence_tournaments')->where('dataset_id', $datasetId)
        ->update(['report' => json_encode($tournament, JSON_THROW_ON_ERROR)]);
    $shadow = app(TournamentShadow::class);
    $ids = $shadow->publish($datasetId);
    expect($ids)->toHaveCount(2);
    expect($shadow->publish($datasetId))->toBe([]);
    $models = DB::table('tournament_shadow_models')->whereIn('shadow_model_id', $ids)->get()->keyBy('task');
    expect($models['outcome']->algorithm)->toBe('decision_tree')
        ->and($models['action']->algorithm)->toBe('weighted_knn');

    // The first recorded candle closes strictly after both artifacts were published.
    $this->travelTo('2024-01-01 04:07:00 UTC');
    IntelligenceFixtures::feature(246, 0.0);
    foreach ($ids as $id) {
        expect($shadow->predict($id))->not->toBeNull();
        expect($shadow->predict($id))->toBeNull();
    }
    $this->assertDatabaseCount('tournament_shadow_predictions', 2);
    expect($shadow->score($models['outcome']->shadow_model_id))->toBe(0);
    $this->assertDatabaseEmpty('tournament_shadow_scores');

    // Complete the lookback and forward horizon. A mature Outcome label
    // must score exactly once, regardless of retry.
    foreach ([245, 247, 248] as $minute) {
        Ticker::query()->create(['exchange' => 'kraken', 'symbol' => 'BTC/USD', 'period' => '1m',
            'microtimestamp' => IntelligenceFixtures::START + $minute * 60000,
            'payload' => json_encode(['open' => '10', 'close' => '10', 'high' => '11', 'low' => '9', 'volume' => '1'])]);
    }
    $this->travelTo('2024-01-01 04:09:00 UTC');
    expect($shadow->score($models['outcome']->shadow_model_id))->toBe(1);
    expect($shadow->score($models['outcome']->shadow_model_id))->toBe(0);

    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
    $evaluation = $this->get(route('owner.evaluations.show', $modelId))->assertOk()
        ->assertSee('Five-class Outcome · research leader: Classification Tree')
        ->assertSee('BUY / HOLD / SELL Action · research leader: Weighted KNN')
        ->assertSee('Fixture Failing Tree')->assertSee('Not eligible')
        ->assertSee('Outcome · Classification Tree')->assertSee('Action · Weighted KNN')
        ->assertSee('Observed leaf count')->assertSee('Number of trees')->assertSee('Hidden layer units');
    // Inspect the actual failed candidate card, not an unrelated zero value.
    $html = $evaluation->getContent();
    $start = strpos($html, 'aria-label="Fixture Failing Tree evaluation"');
    expect($start)->not->toBeFalse();
    $card = substr($html, $start, strpos($html, '</section>', $start) - $start);
    expect($card)->toContain('<span>Walk-forward mean</span><strong>—</strong>')
        ->toContain('<span>Lowest fold</span><strong>—</strong>')
        ->not->toContain('<span>Walk-forward mean</span><strong>0.0%')
        ->not->toContain('Research champion');

    // A research winner, failed candidate and its subsequent shadow evidence
    // must never change the production record, files, or historical signal.
    expect((array) DB::table('intelligence_heads')->first())->toBe((array) $head);
    expect($signal->fresh()->getAttributes())->toBe($before);
    foreach ($originalFiles as $file => $digest) {
        expect(hash_file('sha256', config('intelligence.path').'/'.$file))->toBe($digest);
    }
    $this->assertDatabaseCount('intelligence_models', 1);
    $this->assertDatabaseCount('market_signals', 1);
    $this->assertDatabaseEmpty('client_execution_reports');
    $this->travelTo('2024-01-01 04:05:00 UTC');
    expect($this->withToken($secret)->getJson($clientPath)->assertOk()->json('market.signal'))->toBe($clientSignal);
});

it('retains the published model after a rejected learner, failed training attempt and rollback of a publication transaction', function () {
    $manifest = IntelligenceFixtures::snapshot();
    $report = app(IntelligenceTrainer::class)->train($manifest['dataset_id']);
    $id = $report['model_id'];
    $store = app(ModelStore::class);
    $originalFiles = m457FileDigests();
    $originalReport = DB::table('intelligence_models')->where('model_id', $id)->value('report');
    $originalHead = (array) DB::table('intelligence_heads')->first();
    IntelligenceFixtures::feature(243, 0.0);
    IntelligenceFixtures::feature(244, 0.0);
    $before = app(MarketIntelligence::class)->predict('kraken', 'BTC/USD', '1m');
    expect($before['reason'])->toBe('supported');

    $candidate = $store->load($id);
    $candidate['action']['algorithmic']['algorithm'] = 'random_forest';
    expect(fn () => $store->save($candidate))->toThrow(InvalidArgumentException::class, 'unsupported production algorithm');
    expect(m457FileDigests())->toBe($originalFiles);
    $this->assertDatabaseCount('intelligence_models', 1);

    config(['intelligence.targets.action.settings' => ['k_cap' => 3]]);
    $failed = app(IntelligenceTrainer::class)->train($manifest['dataset_id']);
    expect($failed['status'])->toBe('abstaining')
        ->and($failed['action']['algorithmic']['status'])->toBe('abstaining')
        ->and($failed['outcome']['algorithmic']['status'])->toBe('ready');
    expect((array) DB::table('intelligence_heads')->first())->toBe($originalHead);
    $this->assertDatabaseCount('intelligence_models', 2);

    // Use the existing lossless migration eligibility path to reach the real
    // verification/transaction boundary without making up a better candidate.
    $candidate = $store->load($id);
    $candidate['compacted_from_model_id'] = $id;
    $candidate['generation_key'] = null;
    expect(ModelPromotionPolicy::mayPromote($candidate, $report))->toBeTrue();
    $filesBeforeRollback = m457FileDigests();
    $checks = 0;
    expect(fn () => $store->save($candidate, beforeCommit: function () use (&$checks): void {
        $checks++;
        if ($checks === 2) {
            throw new RuntimeException('Fixture publication guard lost.');
        }
    }))->toThrow(RuntimeException::class, 'Fixture publication guard lost');
    // The exception happened inside the transaction after candidate verification.
    expect(m457FileDigests())->toBe($filesBeforeRollback);
    expect(fn () => $store->save($candidate, beforeCommit: function () use ($filesBeforeRollback): void {
        $added = array_diff_key(m457FileDigests(), $filesBeforeRollback);
        foreach (array_keys($added) as $file) {
            if (str_ends_with($file, '.knowledge.jsonl') && ! str_ends_with($file, '.outcome.knowledge.jsonl')
                && ! str_ends_with($file, '.action.knowledge.jsonl')) {
                file_put_contents(config('intelligence.path').'/'.$file, '', LOCK_EX);
            }
        }
    }))->toThrow(RuntimeException::class, 'checksum');
    expect(m457FileDigests())->toBe($filesBeforeRollback);
    expect((array) DB::table('intelligence_heads')->first())->toBe($originalHead);
    expect(DB::table('intelligence_models')->where('model_id', $id)->value('report'))->toBe($originalReport);
    expect(app(MarketIntelligence::class)->predict('kraken', 'BTC/USD', '1m'))->toBe($before);
    $store->verify($id);
    $this->assertDatabaseCount('intelligence_models', 2);
    $this->assertDatabaseCount('intelligence_heads', 1);
});
