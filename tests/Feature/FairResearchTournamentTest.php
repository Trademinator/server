<?php

use App\Domain\Intelligence\EvaluatedResearchFit;
use App\Domain\Intelligence\FairIncumbentComparison;
use App\Domain\Intelligence\FairResearchTournament;
use App\Domain\Intelligence\FairTournamentMetrics;
use App\Domain\Intelligence\FairTournamentRanking;
use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\RelativePrimaryQuality;
use App\Domain\Intelligence\ResearchAlgorithmParameters;
use App\Domain\Intelligence\TournamentBalanceComparison;
use App\Domain\Intelligence\TournamentComparison;
use App\Domain\Research\DatasetStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\IntelligenceFixtures;

beforeEach(function () {
    $root = sys_get_temp_dir().'/trademinator-fair-'.Str::uuid7();
    config([
        'research.path' => $root.'/research', 'intelligence.path' => $root.'/models',
        'intelligence.knn.min_train_size' => 36, 'intelligence.knn.test_size' => 12,
        'intelligence.knn.min_validation_rows' => 5, 'intelligence.knn.min_directional_predictions' => 1,
        'intelligence.patterns.enabled' => false, 'intelligence.horizon' => 2, 'intelligence.lookback' => 3,
        'intelligence.min_horizon_distance_observations' => 1, 'lead_lag.enabled' => false,
        'human_training.enabled' => false,
    ]);
    $this->travelTo('2024-01-01 04:05:00 UTC');
});

afterEach(function () {
    File::deleteDirectory(dirname(config('research.path')));
});

it('freezes equal search spaces, selects only on folds and repeats seeded observations', function () {
    $source = IntelligenceFixtures::snapshot(240);
    $id = $source['dataset_id'];
    $legacy = '{"version":"legacy","tasks":[]}';
    DB::table('intelligence_tournaments')->insert([
        'dataset_id' => $id, 'market_key' => ModelStore::marketKey('kraken', 'BTC/USD', '1m'),
        'report' => $legacy, 'created_at' => now(), 'updated_at' => now(),
    ]);
    $hash = app(TournamentComparison::class)->freeze($id, 240);
    $service = app(FairResearchTournament::class);
    $report = $service->run($hash, 90, isolate: false);
    $saved = DB::table('intelligence_tournament_runs')->where('run_id', $report['run_id'])->first();
    $manifest = json_decode($saved->manifest, true, flags: JSON_THROW_ON_ERROR);
    expect($manifest['selection_policy'])->toBe(TournamentBalanceComparison::SELECTION)
        ->and($manifest['thresholds']['outcome']['quality_policy'])->toBe(RelativePrimaryQuality::VERSION)
        ->and(array_key_exists('minimum_mean_score', $manifest['thresholds']['outcome']))->toBeFalse();
    expect($saved->status)->toBe('completed')
        ->and(hash('sha256', $saved->manifest))->toBe($report['run_manifest_sha256'])
        ->and($report['incumbent']['reason'])->toBe('no_published_incumbent')
        ->and(DB::table('intelligence_tournaments')->value('report'))->toBe($legacy);
    foreach (['outcome', 'action'] as $target) {
        $task = $report['tasks'][$target];
        expect($task['complete_search'])->toBeTrue()
            ->and($task['production_eligible'])->toBeFalse()
            ->and($task['candidates'])->toHaveCount(4);
        foreach ($task['candidates'] as $algorithm => $candidate) {
            expect($candidate['variants'])->toHaveCount(3)
                ->and($candidate['selected_variant'])->toBe(array_key_first(FairTournamentRanking::order($candidate['variants'])))
                ->and($candidate['holdout']['status'])->toBe('evaluated')
                ->and($candidate['holdout']['variant_id'])->toBe($candidate['selected_variant'])
                ->and($candidate['holdout']['split_sha256'])->toBe($task['holdout_split_sha256']);
            foreach ($candidate['variants'] as $variant => $result) {
                expect($result['folds'])->toHaveCount(3)->and($result)->not->toHaveKey('holdout');
                foreach ($result['folds'] as $fold) {
                    expect($fold['status'])->toBe('evaluated', $algorithm.' '.($fold['reason'] ?? ''))
                        ->and($fold['seed'])->toBe($manifest['candidates'][$target][$algorithm][$variant]['splits'][$fold['split_sha256']]['seed']);
                }
            }
        }
        if ($task['research_leader'] !== null) {
            expect($task['research_leader'])->toBe($task['validation_leader']);
        }
    }
    $again = $service->run($hash, 90, isolate: true);
    foreach (['outcome', 'action'] as $target) {
        expect($again['tasks'][$target]['validation_rank'])->toBe($report['tasks'][$target]['validation_rank']);
        foreach ($report['tasks'][$target]['candidates'] as $algorithm => $candidate) {
            expect($again['tasks'][$target]['candidates'][$algorithm]['selected_variant'])->toBe($candidate['selected_variant'])
                ->and($again['tasks'][$target]['candidates'][$algorithm]['holdout']['observations_sha256'])->toBe($candidate['holdout']['observations_sha256']);
        }
    }
    $this->assertDatabaseCount('intelligence_tournament_runs', 2);
    $this->assertDatabaseEmpty('intelligence_heads');
    $this->assertDatabaseEmpty('tournament_shadow_models');
    $this->assertDatabaseEmpty('market_signals');
})->skip(fn () => extension_loaded('tensor'), 'Native tensor seeding is intentionally not qualified.');

it('scores a bounded holdout in an isolated worker with a full training set larger than the old input and fit limits', function () {
    $source = IntelligenceFixtures::snapshot(25000, period: '1h');
    $comparison = app(TournamentComparison::class);
    $hash = $comparison->freeze($source['dataset_id'], 100);
    $cohort = $comparison->load($hash);
    $service = app(FairResearchTournament::class);
    $manifest = $service->manifest($hash, $cohort, 90, 'distributed');
    $split = $cohort['targets']['action']['holdout'];
    $variants = $manifest['candidates']['action']['weighted_knn'];
    $id = array_key_first($variants);
    $result = $service->evaluateSplit($cohort['rows'], 'action', 'weighted_knn', $id, $variants[$id], $split,
        $manifest['thresholds']['action'], $manifest['runtime'], hrtime(true) + 60_000_000_000, true, true, true);
    expect($result['status'])->toBe('evaluated', $result['reason'] ?? '')
        ->and($result['evaluated'])->toBe(20);
    $fit = $result['fitted_artifact'];
    $artifact = EvaluatedResearchFit::decode($fit);
    expect($artifact['training_rows'])->toBeGreaterThan(24000)
        ->and($artifact['training_rows'])->toBe(count($split['train']))
        ->and($artifact['trained_until_ms'])->toBeLessThan($split['test_from_ms'])
        ->and(strlen(serialize($artifact)))->toBeGreaterThan(EvaluatedResearchFit::MAX_BYTES)
        ->and(strlen(base64_decode($fit['base64'], true)))->toBeLessThan(EvaluatedResearchFit::MAX_BYTES);
    $fit['sha256'] = str_repeat('0', 64);
    expect(fn () => EvaluatedResearchFit::decode($fit))->toThrow(RuntimeException::class, 'checksum');
});

it('rejects an incumbent trained on the comparison and scores an actual earlier automatic Outcome artifact on a later holdout', function () {
    $source = IntelligenceFixtures::snapshot(240);
    $report = app(IntelligenceTrainer::class)->train($source['dataset_id']);
    expect($report['status'])->toBe('ready');
    $service = app(TournamentComparison::class);
    $incumbent = app(FairIncumbentComparison::class);
    $same = $service->load($service->freeze($source['dataset_id'], 240));
    $pin = $incumbent->pin($same);
    expect($pin['model_id'])->toBe($report['model_id']);
    $result = $incumbent->evaluate($pin, $same, 'outcome', 0.6, hrtime(true) + 10_000_000_000);
    expect($result['reason'])->toBe('incumbent_not_available_before_holdout');
    $this->travelTo('2024-01-02 00:00:00 UTC');
    $later = IntelligenceFixtures::snapshot(1000);
    $cohort = $service->load($service->freeze($later['dataset_id'], 240));
    $pin = $incumbent->pin($cohort);
    $actual = $incumbent->evaluate($pin, $cohort, 'outcome', 0.6, hrtime(true) + 20_000_000_000);
    expect($actual['status'])->toBe('evaluated', $actual['reason'] ?? '')
        ->and($actual['evaluated'])->toBe(count($cohort['targets']['outcome']['holdout']['test']))
        ->and($actual['model_id'])->toBe($report['model_id'])
        ->and($actual['split_sha256'])->toBe($cohort['targets']['outcome']['holdout']['split_sha256']);
    expect($incumbent->evaluate($pin, $cohort, 'action', 0.6, hrtime(true) + 10_000_000_000)['reason'])->toBe('legacy_action_label_maturity_unverified');
    $this->assertDatabaseCount('intelligence_heads', 1);
    $this->assertDatabaseCount('intelligence_models', 1);
    $this->assertDatabaseEmpty('market_signals');
});

it('records a bounded incomplete comparison without manufacturing a champion', function () {
    $source = IntelligenceFixtures::snapshot(240);
    $hash = app(TournamentComparison::class)->freeze($source['dataset_id'], 240);
    $this->artisan('trademinator:tournament-compare', ['cohort' => $hash, '--budget-seconds' => 1])->expectsOutputToContain('Run UUID:')->assertSuccessful();
    $row = DB::table('intelligence_tournament_runs')->first();
    $report = json_decode($row->report, true, flags: JSON_THROW_ON_ERROR);
    foreach ($report['tasks'] as $task) {
        expect($task['complete_search'])->toBeFalse()->and($task['research_leader'])->toBeNull()->and($task['production_eligible'])->toBeFalse();
    }
    $this->assertDatabaseEmpty('intelligence_tournaments');
    $this->assertDatabaseEmpty('tournament_shadow_models');
    $this->assertDatabaseEmpty('intelligence_heads');
});

it('does not let final holdout labels influence seeds or validation parameter selection', function () {
    $source = IntelligenceFixtures::snapshot(240);
    $comparison = app(TournamentComparison::class);
    $service = app(FairResearchTournament::class);
    $originalHash = $comparison->freeze($source['dataset_id'], 240);
    $original = $service->run($originalHash, 90, isolate: false);
    $cohort = $comparison->load($originalHash);
    $path = app(DatasetStore::class)->directory($source['dataset_id']);
    $rows = array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($path.'/rows.jsonl'));
    $holdout = $cohort['targets']['outcome']['holdout']['test'];
    foreach ($holdout as $index) {
        $position = $cohort['rows'][$index]['source_index'];
        $rows[$position]['label'] = $rows[$position]['label'] === 'bull' ? 'bear' : 'bull';
        $rows[$position]['action_label'] = $rows[$position]['action_label'] === 'buy' ? 'sell' : 'buy';
    }
    $bytes = implode('', array_map(fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)."\n", $rows));
    // Separate frozen dataset, not an alteration to the original.
    $changed = $source;
    $changed['dataset_id'] = (string) Str::uuid7();
    $changed['rows_sha256'] = hash('sha256', $bytes);
    $newPath = app(DatasetStore::class)->directory($changed['dataset_id']);
    mkdir($newPath, 0700, true);
    file_put_contents($newPath.'/rows.jsonl', $bytes);
    file_put_contents($newPath.'/manifest.json', json_encode($changed, JSON_THROW_ON_ERROR));
    DB::table('research_datasets')->insert(['dataset_id' => $changed['dataset_id'], 'manifest' => json_encode($changed, JSON_THROW_ON_ERROR), 'created_at' => now()]);
    $changedHash = $comparison->freeze($changed['dataset_id'], 240);
    expect($changedHash)->not->toBe($originalHash);
    $modified = $service->run($changedHash, 90, isolate: false);
    foreach (['outcome', 'action'] as $target) {
        expect($modified['tasks'][$target]['validation_rank'])->toBe($original['tasks'][$target]['validation_rank'])
            ->and($modified['tasks'][$target]['validation_leader'])->toBe($original['tasks'][$target]['validation_leader']);
        foreach ($original['tasks'][$target]['candidates'] as $name => $candidate) {
            $after = $modified['tasks'][$target]['candidates'][$name];
            expect($after['selected_variant'])->toBe($candidate['selected_variant']);
            foreach ($candidate['variants'] as $variant => $value) {
                expect(array_column($after['variants'][$variant]['folds'], 'seed'))->toBe(array_column($value['folds'], 'seed'))
                    ->and(array_column($after['variants'][$variant]['folds'], 'observations_sha256'))->toBe(array_column($value['folds'], 'observations_sha256'));
            }
            expect($after['holdout']['observations_sha256'])->not->toBe($candidate['holdout']['observations_sha256']);
        }
    }
    $this->assertDatabaseEmpty('intelligence_heads');
})->skip(fn () => extension_loaded('tensor'), 'Native tensor seeding is intentionally not qualified.');

it('compares the earlier Action learner with explicit maturity and matching fee policy independently of Outcome availability', function (bool $outcomeAvailable) {
    $datasets = app(DatasetStore::class);
    $policy = ['taker_fee' => 0.002, 'formula' => 'H=round(sum(d*freq)/sum(freq))', 'history_policy' => 'all_available_eligible_history'];
    $snapshot = function (int $count, array $policy) use ($datasets): array {
        $manifest = IntelligenceFixtures::snapshot($count);
        $dir = $datasets->directory($manifest['dataset_id']);
        $rows = array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($dir.'/rows.jsonl'));
        foreach ($rows as &$row) {
            $row['action_label_available_at_ms'] = $row['label_available_at_ms'];
        }
        unset($row);
        $bytes = implode('', array_map(fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR)."\n", $rows));
        $manifest['rows_sha256'] = hash('sha256', $bytes);
        $manifest['action_label_analysis'] = $policy;
        file_put_contents($dir.'/rows.jsonl', $bytes);
        file_put_contents($dir.'/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        DB::table('research_datasets')->where('dataset_id', $manifest['dataset_id'])->update(['manifest' => json_encode($manifest, JSON_THROW_ON_ERROR)]);

        return $manifest;
    };
    $early = $snapshot(240, $policy);
    $report = app(IntelligenceTrainer::class)->train($early['dataset_id']);
    expect($report['status'])->toBe('ready');
    if (! $outcomeAvailable) {
        $store = app(ModelStore::class);
        $model = $store->forPrediction($report['model_id']);
        $model['outcome']['algorithmic']['algorithm'] = $report['outcome']['algorithmic']['algorithm'] = 'unavailable_outcome';
        $bytes = serialize($model);
        file_put_contents($store->path($report['model_id']), $bytes);
        DB::table('intelligence_models')->where('model_id', $report['model_id'])->update([
            'report' => json_encode($report, JSON_THROW_ON_ERROR), 'sha256' => hash('sha256', $bytes),
        ]);
    }
    $this->travelTo('2024-01-02 00:00:00 UTC');
    $later = $snapshot(1000, $policy);
    $service = app(TournamentComparison::class);
    $cohort = $service->load($service->freeze($later['dataset_id'], 240));
    $incumbent = app(FairIncumbentComparison::class);
    $pin = $incumbent->pin($cohort);
    $result = $incumbent->evaluate($pin, $cohort, 'action', 0.6, hrtime(true) + 20_000_000_000);
    expect($result['status'])->toBe('evaluated', $result['reason'] ?? '')
        ->and($result['evaluated'])->toBe(count($cohort['targets']['action']['holdout']['test']))
        ->and($result['model_id'])->toBe($report['model_id']);
    $different = $snapshot(1000, [...$policy, 'taker_fee' => 0.003]);
    $different = $service->load($service->freeze($different['dataset_id'], 240));
    expect($incumbent->evaluate($incumbent->pin($different), $different, 'action', 0.6, hrtime(true) + 20_000_000_000)['reason'])
        ->toBe('incumbent_action_label_fee_not_comparable');
    $this->assertDatabaseCount('intelligence_heads', 1);
    $this->assertDatabaseEmpty('market_signals');
})->with(['supported Outcome' => [true], 'unavailable Outcome' => [false]]);

it('uses relative confirmation to veto the frozen validation leader without choosing a holdout winner', function () {
    $classes = TournamentComparison::TARGETS['outcome'];
    $split = str_repeat('a', 64);
    $points = [];
    for ($i = 0; $i < 20; $i++) {
        $label = $i < 12 ? 'bear' : 'bull';
        $points[] = FairTournamentMetrics::observation(['outcome' => $label, 'decision_at_ms' => $i + 1],
            'outcome', $classes, ['bear' => 0.6, 'bull' => 0.4], 0.6);
    }
    $holdout = fn ($items) => [...FairTournamentMetrics::summarize($items, 'outcome', $classes),
        'observations' => $items, 'split_sha256' => $split];
    $low = $holdout($points);
    $high = $holdout(array_map(fn ($p) => [...$p, 'predicted' => $p['actual'], 'confidence' => 0.9], $points));
    $cohort = ['targets' => ['outcome' => ['holdout' => ['split_sha256' => $split]]]];
    $selection = ['complete_search' => true, 'validation_leader' => 'a', 'validation_rank' => ['a', 'b'],
        'candidates' => [
            'a' => ['selected_variant' => 'v1', 'validation' => ['complete' => true, 'validation_eligible' => true]],
            'b' => ['selected_variant' => 'v2', 'validation' => ['complete' => true, 'validation_eligible' => true]],
        ]];
    $fair = app(FairResearchTournament::class);
    $thresholds = ResearchAlgorithmParameters::relativeThresholds('outcome');
    $noIncumbent = fn () => ['status' => 'unavailable', 'reason' => 'no_published_incumbent'];
    $worse = $fair->finishTarget($cohort, 'outcome', $selection, $thresholds, fn ($name) => $name === 'a' ? $low : $high, $noIncumbent);
    expect($worse['complete_evaluation'])->toBeTrue()
        ->and($worse['validation_leader'])->toBe('a')
        ->and($worse['research_leader'])->toBeNull()
        ->and($worse['relative_holdout']['status'])->toBe('worse')
        ->and($worse['candidates']['a']['holdout_failed_gates'])->toContain('relative_holdout_quality_not_established')
        ->and($worse['candidates']['b']['eligible'])->toBeTrue();
    $equal = $fair->finishTarget($cohort, 'outcome', $selection, $thresholds, fn () => $low, $noIncumbent);
    expect($low['score'])->toBeLessThan(0.20)
        ->and($equal['research_leader'])->toBe('a')
        ->and($equal['relative_holdout']['status'])->toBe('equal')
        ->and($equal['production_eligible'])->toBeFalse();
    $againstIncumbent = $fair->finishTarget($cohort, 'outcome', $selection, $thresholds, fn () => $low, fn () => $high);
    expect($againstIncumbent['research_leader'])->toBe('a')
        ->and($againstIncumbent['incumbent_comparison']['relative_quality']['status'])->toBe('worse')
        ->and($againstIncumbent['production_eligible'])->toBeFalse();
    $legacy = $fair->finishTarget($cohort, 'outcome', $selection, ResearchAlgorithmParameters::validationThresholds('outcome'),
        fn () => $low, $noIncumbent);
    expect(array_key_exists('relative_holdout', $legacy))->toBeFalse();
});
