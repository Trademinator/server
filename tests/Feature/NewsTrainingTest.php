<?php

use App\Domain\Intelligence\ComparisonDigest;
use App\Domain\Intelligence\FairTournamentMetrics;
use App\Domain\News\NewsEvaluation;
use App\Domain\News\NewsFeatures;
use App\Domain\News\NewsLearner;
use App\Domain\News\NewsShadow;
use App\Domain\News\NewsTournament;
use App\Domain\Research\SemanticLabels;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('fits and restores a probability distribution for each News learner', function (string $algorithm) {
    $training = [];
    for ($i = 0; $i < 125; $i++) {
        $training[] = ['vector' => [(float) ($i % 5) - 2., (float) ($i % 3)], 'label' => SemanticLabels::OUTCOMES[$i % 5]];
    }
    $model = NewsLearner::fit($algorithm, $training);
    $fit = unserialize(serialize($model));
    $scores = NewsLearner::scores($fit, [0., 1.]);
    expect($scores)->not->toBeEmpty()
        ->and(FairTournamentMetrics::prediction(SemanticLabels::OUTCOMES, $scores, .6))->toHaveKeys(['predicted', 'supported']);
})->with(array_keys(NewsLearner::MINIMUM));

it('fits vocabulary, missing indicators and scale only on available training text', function () {
    $extract = static fn (string $title, float $exposure) => NewsFeatures::sparse(['title' => $title, 'language' => 'en'], ['exposure' => $exposure], [], 90000);
    $transform = NewsFeatures::fit([$extract('exchange halts deposits', .3), $extract('exchange issue', .8), $extract('ether upgrade', .6)], 1, 64);
    expect($transform['idf'])->toHaveKey('h:en:exchange')
        ->and($transform['scale']['x:exposure'][0])->toBe(.6)
        ->and(NewsFeatures::vector($transform, $extract('unknown', .6)))->toEqual(NewsFeatures::vector($transform, $extract('unseen', .6)))
        ->and(NewsFeatures::supports($extract('header', .7), 2))->toBeFalse();
});

it('retains early training rows and purges late labels before every scoring block', function () {
    $rows = [];
    for ($i = 0; $i < 1000; $i++) {
        $t = $i * 3600000;
        $rows[] = ['decision_at_ms' => $t + 10, 'start' => $t, 'available' => $t + 7200000];
    }
    $split = NewsEvaluation::split($rows, ComparisonDigest::hash($rows), 3600000000);
    expect($split['folds'])->toHaveCount(3);
    foreach ([...$split['folds'], $split['holdout']] as $block) {
        expect($block['train'][0])->toBe(0)
            ->and($block['purged_rows'])->toBe(1)
            ->and($block['train_labels_available_by_ms'])->toBeLessThan($block['test_from_ms']);
    }
});

it('keeps non-isolated outcomes and immature labels out of the frozen cohort', function () {
    $market = (string) Str::uuid();
    foreach ([15, 1, 0] as $mask) {
        DB::table('news_observations')->insert(['market_id' => $market, 'period' => '1h', 'event_id' => (string) Str::uuid(),
            'version' => str_repeat('a', 64), 'published_ms' => 1, 'c0_ms' => 0, 'c1_ms' => 10, 'c2_ms' => 20, 'features' => '{}',
            'mask' => $mask, 'available1_ms' => 10, 'available2_ms' => 20, 't1' => 'bear', 't2' => 'neutral', 't3' => 'bull', 'updated_at' => now()]);
    }
    expect(NewsEvaluation::rows($market, '1h', 'T1', 10))->toBeEmpty()
        ->and(NewsEvaluation::rows($market, '1h', 'T1', 11))->toHaveCount(2)
        ->and(NewsEvaluation::rows($market, '1h', 'T3', 21))->toHaveCount(1)
        ->and(NewsEvaluation::rows($market, '1h', 'T4', 21))->toBeEmpty()
        ->and(NewsEvaluation::rows($market, '30m', 'T1', 21))->toBeEmpty();
});

it('captures at most once before close, respects rollout mode and revokes affected fits', function () {
    $market = (string) Str::uuid();
    $now = now()->getTimestampMs();
    $id = DB::table('news_observations')->insertGetId(['market_id' => $market, 'period' => '1h', 'event_id' => (string) Str::uuid(),
        'version' => str_repeat('a', 64), 'published_ms' => $now - 10, 'c0_ms' => $now - 1000, 'c1_ms' => $now + 50000, 'c2_ms' => $now + 101000,
        'features' => '{"exposure":0.9}', 'mask' => 15, 'updated_at' => now()]);
    $name = 'weighted_knn.NEWS_F1';
    $run = DB::table('news_tournaments')->insertGetId(['market_id' => $market, 'period' => '1h', 'target' => 'T1', 'leader' => $name,
        'cutoff_ms' => $now - 3000, 'shadow_ms' => $now - 2000, 'expires_ms' => $now - 1, 'status' => 'active', 'sample' => str_repeat('b', 64),
        'manifest' => ComparisonDigest::encode(['ids' => [], 'policy' => NewsEvaluation::policy()])]);
    $terms = NewsFeatures::sparse(['title' => 'protocol upgrade'], ['exposure' => .9], [], $now);
    $transform = NewsFeatures::fit([$terms], 1, 64);
    $model = NewsLearner::fit('weighted_knn', array_fill(0, 12, ['vector' => NewsFeatures::vector($transform, $terms), 'label' => 'bull']));
    $encrypted = Crypt::encryptString(base64_encode(gzcompress(serialize([str_repeat('b', 64), $name, $run, [$transform, $model]]))));
    DB::table('news_candidates')->insert(['run_id' => $run, 'name' => $name, 'artifact' => $encrypted]);
    config(['news.mode' => 'off']);
    $this->artisan('trademinator:news-training capture')->assertSuccessful();
    expect(DB::table('news_predictions')->count())->toBe(0);
    config(['news.mode' => 'paper']);
    app(NewsTournament::class)->dispatch();
    expect(DB::table('news_tournaments')->find($run)->status)->toBe('active');
    $this->artisan('trademinator:news-training capture')->assertSuccessful();
    $this->artisan('trademinator:news-training capture')->assertSuccessful();
    // No historical article exists, so a text model abstains without an extra request.
    expect(DB::table('news_predictions')->count())->toBe(1)
        ->and((bool) DB::table('news_predictions')->value('qualified'))->toBeFalse();
    app(NewsTournament::class)->invalidate($id);
    expect((bool) DB::table('news_predictions')->value('valid'))->toBeFalse();
});
it('locks the validation leader, compares identical holdout rows, then requires paired prospective evidence', function () {
    $this->travelTo(now('America/Toronto')->setDate(2026, 12, 19)->setTime(10, 0));
    config(['news.mode' => 'shadow', 'intelligence.outcome.min_supported_predictions' => 25]);
    $market = (string) Str::uuid();
    $now = now()->getTimestampMs();
    $scope = ['market_id' => $market, 'period' => '1h', 'target' => 'T1'];
    $run = DB::table('news_tournaments')->insertGetId($scope + ['cutoff_ms' => $now - 3000, 'expires_ms' => $now + 14 * NewsEvaluation::DAY,
        'status' => 'validation', 'sample' => str_repeat('a', 64), 'manifest' => ComparisonDigest::encode(['ids' => [], 'policy' => NewsEvaluation::policy()])]);
    $candidates = DB::table('news_candidates')->where('run_id', $run);
    $tournament = app(NewsTournament::class);
    $leader = 'weighted_knn.NEWS_F1';
    $benchmark = 'weighted_knn.NEWS_F5';
    $terms = NewsFeatures::sparse(['title' => 'exchange halts deposits'], ['exposure' => .75], [], $now);
    $transform = NewsFeatures::fit([$terms], 1, 64);
    $model = NewsLearner::fit('weighted_knn', array_fill(0, 12, ['vector' => NewsFeatures::vector($transform, $terms), 'label' => 'bull']));
    foreach ([$leader, $benchmark] as $name) {
        $evidence = ['validation' => ['complete' => true, 'validation_eligible' => true, 'walk_forward_mean' => $name === $leader ? .75 : .5]];
        DB::table('news_candidates')->insert(['run_id' => $run, 'step' => 3, 'name' => $name, 'evidence' => ComparisonDigest::encode($evidence)]);
    }
    $tournament->advance($run);
    expect(DB::table('news_tournaments')->find($run)->leader)->toBe($leader);
    foreach ($candidates->get() as $entry) {
        $points = [];
        $name = $entry->name;
        for ($i = 0; $i < 50; $i++) {
            $outcome = SemanticLabels::OUTCOMES[$i % 5];
            $points[] = FairTournamentMetrics::observation(['decision_at_ms' => $i, 'outcome' => $outcome],
                'outcome', SemanticLabels::OUTCOMES, [$name === $leader ? $outcome : 'neutral' => 1.], .6);
        }
        $evidence = json_decode($entry->evidence, true);
        $evidence['holdout'] = FairTournamentMetrics::summarize($points, 'outcome', SemanticLabels::OUTCOMES) + ['observations' => $points, 'split_sha256' => 'immutable'];
        $evidence['baseline'] = ['class' => 'neutral', 'macro_f1' => .1];
        $artifact = Crypt::encryptString(base64_encode(gzcompress(serialize([str_repeat('a', 64), $name, $run, [$transform, $model]]))));
        DB::table('news_candidates')->where('id', $entry->id)->update(['step' => 4, 'evidence' => ComparisonDigest::encode($evidence), 'artifact' => $artifact]);
    }
    $tournament->advance($run);
    $tournaments = DB::table('news_tournaments');
    expect($tournaments->find($run)->status)->toBe('shadow');
    $shadow = app(NewsShadow::class);
    $shadow->review($tournaments->find($run));
    expect($tournaments->find($run)->status)->toBe('shadow');
    foreach (SemanticLabels::OUTCOMES as $index => $outcome) {
        $t = $now + ($index + 1) * 3600000;
        $id = DB::table('news_observations')->insertGetId(['market_id' => $market, 'period' => '1h', 'event_id' => (string) Str::uuid(),
            'version' => str_repeat('b', 64), 'published_ms' => $t + 1, 'c0_ms' => $t, 'c1_ms' => $t + 3600000, 'c2_ms' => $t + 7200000,
            'features' => '{}', 'mask' => 1, 't1' => $outcome, 'available1_ms' => $t + 3600000, 'updated_at' => now()]);
        DB::table('news_predictions')->insert(['run_id' => $run, 'observation_id' => $id, 'target' => 'T1',
            'version' => str_repeat('b', 64), 'mode' => 'shadow', 'predicted_ms' => $t + 5, 'outcome' => $outcome, 'qualified' => false,
            'evidence' => ComparisonDigest::encode(['leader' => [$outcome => 1.], 'market' => ['neutral' => 1.]])]);
    }
    $this->travel(7)->days();
    $shadow->review($tournaments->find($run));
    expect($tournaments->find($run)->status)->toBe('active');
    $tournament->invalidate($id, 1);
    expect($tournaments->find($run)->status)->toBe('active');
    $tournament->invalidate($id);
    expect($tournaments->find($run)->status)->toBe('closed');
});
