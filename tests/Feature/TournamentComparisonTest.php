<?php

use App\Domain\Intelligence\ComparisonDigest;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\ResearchTournament;
use App\Domain\Intelligence\TournamentComparison;
use App\Domain\Intelligence\TournamentRunStore;
use App\Domain\MarketData\MarketPurge;
use App\Domain\Research\DatasetStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\IntelligenceFixtures;

beforeEach(function () {
    $root = sys_get_temp_dir().'/trademinator-comparisons-'.Str::uuid7();
    config(['research.path' => $root.'/research', 'intelligence.path' => $root.'/models', 'archive.root' => $root.'/archive']);
    $this->travelTo('2024-03-01 00:00:00 UTC');
});

afterEach(function () {
    File::deleteDirectory(dirname(config('research.path')));
});

function comparisonEditRows(array $manifest, Closure $modify): array
{
    $dir = app(DatasetStore::class)->directory($manifest['dataset_id']);
    $rows = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($dir.'/rows.jsonl'));
    $modify($rows);
    $bytes = implode('', array_map(static fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)."\n", $rows));
    $manifest['rows_sha256'] = hash('sha256', $bytes);
    file_put_contents($dir.'/rows.jsonl', $bytes);
    file_put_contents($dir.'/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    DB::table('research_datasets')->where('dataset_id', $manifest['dataset_id'])->update(['manifest' => json_encode($manifest, JSON_THROW_ON_ERROR)]);

    return $manifest;
}

it('freezes the identical chronological sample and target splits once across repeated requests', function () {
    $manifest = IntelligenceFixtures::snapshot(1000, period: '1h');
    $service = app(TournamentComparison::class);
    $hash = $service->freeze($manifest['dataset_id'], 120);
    expect($service->freeze($manifest['dataset_id'], 120))->toBe($hash);
    $cohort = $service->load($hash);
    $sample = array_slice($cohort['rows'], 0, $cohort['sampled_rows']);
    expect($cohort['source_rows'])->toBe(1000)
        ->and($cohort['sampled_rows'])->toBe(120)
        ->and($cohort['window_rows'])->toBe(718)
        ->and($cohort['source_rows_sha256'])->toBe($manifest['rows_sha256'])
        ->and($cohort['sample_sha256'])->toBe(ComparisonDigest::hash($sample))
        ->and($cohort['training_policy'])->toBe(TournamentComparison::TRAINING_POLICY)
        ->and($cohort['history_from_ms'])->toBe($manifest['as_of_ms'] - 30 * 86400000);
    $expectedPositions = [];
    $eligible = range(282, 999);
    foreach ($eligible as $i => $position) {
        if (intdiv($i * 120, count($eligible)) !== intdiv(($i + 1) * 120, count($eligible))) {
            $expectedPositions[] = $position;
        }
    }
    expect(array_column($sample, 'source_index'))->toBe($expectedPositions);
    foreach ($cohort['targets'] as $target) {
        $holdout = $target['holdout'];
        expect($target['folds'])->toHaveCount(3);
        foreach ([...$target['folds'], $holdout] as $split) {
            $training = TournamentComparison::materialize($cohort['rows'], $split['train']);
            $firstTest = $sample[$split['test'][0]]['source_index'];
            // Labels in the fixture mature two intervals after each decision.
            expect(array_column($training, 'source_index'))->toBe(range(0, $firstTest - 3))
                ->and($split['test_from_ms'])->toBeGreaterThanOrEqual($cohort['history_from_ms'])
                ->and($split['test_until_ms'])->toBeLessThanOrEqual($cohort['history_as_of_ms'])
                ->and(max($split['test']))->toBeLessThan($cohort['sampled_rows'])
                ->and($split['purged_rows'])->toBe(2);
            expect(array_intersect($split['train'], $split['test']))->toBe([])
                ->and($split['train_labels_available_by_ms'])->toBeLessThan($split['test_from_ms']);
        }
        foreach ($target['folds'] as $split) {
            expect(array_diff([...$split['train'], ...$split['test']], $holdout['train']))->toBe([]);
        }
    }
    $this->assertDatabaseCount('tournament_comparison_cohorts', 1);
    $this->artisan('trademinator:tournament-cohort', ['--inspect' => $hash])->expectsOutputToContain($hash)->assertSuccessful();
    expect($service->freeze($manifest['dataset_id'], 100))->not->toBe($hash);
    $this->assertDatabaseCount('tournament_comparison_cohorts', 2);
    $this->assertDatabaseEmpty('intelligence_tournament_runs');
});

it('adds historical labels only after maturity for each target and keeps scoring dates and replay positions fixed', function () {
    $source = IntelligenceFixtures::snapshot(1000, period: '1h');
    $service = app(TournamentComparison::class);
    $original = $service->prepare($source['dataset_id'], 120);
    $boundary = $original['targets']['action']['folds'][0]['test_from_ms'];
    $source = comparisonEditRows($source, function (array &$rows) use ($boundary): void {
        $rows[0]['action_label_available_at_ms'] = $boundary;
        $rows[1]['action_label_available_at_ms'] = null;
        $rows[2]['action_label_available_at_ms'] = $rows[2]['decision_at_ms'];
        $rows[3]['action_label'] = 'other';
        $rows[4]['action_label_available_at_ms'] = $rows[4]['label_available_at_ms'];
        $rows[4]['label_available_at_ms'] = $boundary;
    });
    $hash = $service->freeze($source['dataset_id'], 120);
    File::deleteDirectory(app(DatasetStore::class)->directory($source['dataset_id']));
    $cohort = $service->load($hash);
    expect($cohort['sample_sha256'])->toBe($original['sample_sha256'])
        ->and($cohort['training_history_sha256'])->not->toBe($original['training_history_sha256']);
    foreach (['action', 'outcome'] as $target) {
        $before = $original['targets'][$target];
        $after = $cohort['targets'][$target];
        expect(array_column($after['folds'], 'test'))->toBe(array_column($before['folds'], 'test'))
            ->and($after['holdout']['test'])->toBe($before['holdout']['test'])
            ->and($after['folds'][0]['split_sha256'])->not->toBe($before['folds'][0]['split_sha256']);
    }
    $training = static fn (string $target, int $fold): array => array_column(
        TournamentComparison::materialize($cohort['rows'], $cohort['targets'][$target]['folds'][$fold]['train']), 'source_index');
    expect($training('action', 0))->not->toContain(0, 1, 2, 3)
        ->and($training('action', 0))->toContain(4)
        ->and($training('action', 1))->toContain(0)
        ->and($training('action', 1))->not->toContain(1, 2, 3)
        ->and($training('outcome', 0))->toContain(0, 1, 2, 3)
        ->and($training('outcome', 0))->not->toContain(4)
        ->and($training('outcome', 1))->toContain(4);
});

it('excludes future or missing target labels without discarding the other target or inventing maturity', function () {
    $manifest = IntelligenceFixtures::snapshot(120);
    $manifest = comparisonEditRows($manifest, function (array &$rows) use ($manifest): void {
        foreach ($rows as &$row) {
            $row['action_label_available_at_ms'] = $row['label_available_at_ms'];
        }
        unset($row);
        $rows[3]['action_label_available_at_ms'] = null;
        $rows[4]['action_label_available_at_ms'] = $manifest['as_of_ms'] + 1;
        $rows[5]['label_available_at_ms'] = $manifest['as_of_ms'] + 1;
        $rows[6]['label'] = null;
        $rows[7]['action_label'] = 'invalid';
        unset($rows[8]['action_label_available_at_ms']);
    });
    $service = app(TournamentComparison::class);
    $cohort = $service->load($service->freeze($manifest['dataset_id'], 120));
    $outcome = $cohort['targets']['outcome'];
    $action = $cohort['targets']['action'];
    expect($outcome['indices'])->toContain(3, 4, 7, 8)
        ->and($outcome['indices'])->not->toContain(5, 6)
        ->and($action['indices'])->toContain(5, 6, 8)
        ->and($action['indices'])->not->toContain(3, 4, 7)
        ->and($action['excluded']['missing_or_invalid_label_time'])->toBe(1)
        ->and($action['excluded']['immature_label'])->toBe(1)
        ->and($action['excluded']['invalid_label'])->toBe(1)
        ->and($outcome['excluded']['immature_label'])->toBe(1)
        ->and($outcome['excluded']['missing_label'])->toBe(1)
        ->and($action['legacy_action_times'])->toBe(1)
        ->and($action['target_sha256'])->not->toBe($outcome['target_sha256']);
    foreach ($cohort['targets'] as $target) {
        foreach ([...$target['folds'], $target['holdout']] as $split) {
            expect($split['train_labels_available_by_ms'])->toBeLessThan($split['test_from_ms']);
        }
    }
});

it('preserves the legacy report and every new run while reusing a cohort after source files disappear', function () {
    $manifest = IntelligenceFixtures::snapshot(120);
    $id = $manifest['dataset_id'];
    $legacy = json_encode(['version' => ResearchTournament::VERSION, 'dataset_id' => $id, 'tasks' => [], 'historical' => 'untouched'], JSON_THROW_ON_ERROR);
    DB::table('intelligence_tournaments')->insert([
        'dataset_id' => $id, 'market_key' => ModelStore::marketKey('kraken', 'BTC/USD', '1m'),
        'report' => $legacy, 'created_at' => now()->subDay(), 'updated_at' => now()->subDay(),
    ]);
    $engine = app(ResearchTournament::class);
    $first = $engine->run($id, 110);
    $record = DB::table('intelligence_tournament_runs')->where('run_id', $first['run_id'])->first();
    expect($record->status)->toBe('completed')
        ->and(hash('sha256', $record->manifest))->toBe($first['run_manifest_sha256'])
        ->and(hash('sha256', $record->report))->toBe($record->report_sha256)
        ->and(DB::table('intelligence_tournament_runs')->where('status', 'legacy')->value('report'))->toBe($legacy);
    $runManifest = json_decode($record->manifest, true, flags: JSON_THROW_ON_ERROR);
    $cohort = app(TournamentComparison::class)->load($first['cohort_sha256']);
    foreach ($first['tasks'] as $target => $result) {
        foreach ($result['candidates'] as $name => $candidate) {
            expect($candidate['split_sha256'])->toBe($cohort['targets'][$target]['holdout']['split_sha256'])
                ->and(ComparisonDigest::hash($candidate['diagnostics']['parameters']))
                ->toBe(ComparisonDigest::hash($runManifest['candidates'][$target][$name]['parameters_by_split'][$candidate['split_sha256']]));
            foreach ($candidate['folds'] as $i => $fold) {
                expect($fold['split_sha256'])->toBe($cohort['targets'][$target]['folds'][$i]['split_sha256']);
            }
        }
    }
    File::deleteDirectory(app(DatasetStore::class)->directory($id));
    expect(fn () => $engine->run($id, 110))->toThrow(RuntimeException::class);
    expect(DB::table('intelligence_tournaments')->where('dataset_id', $id)->value('report'))->toBe($record->report);
    $second = $engine->runCohort($first['cohort_sha256']);
    expect($second['run_id'])->not->toBe($first['run_id'])
        ->and($second['run_manifest_sha256'])->toBe($first['run_manifest_sha256'])
        ->and($second['sample_sha256'])->toBe($first['sample_sha256']);
    config(['intelligence.knn.min_confidence' => 0.71]);
    $third = $engine->runCohort($first['cohort_sha256']);
    expect($third['run_manifest_sha256'])->not->toBe($first['run_manifest_sha256'])
        ->and($third['cohort_sha256'])->toBe($first['cohort_sha256']);
    expect((array) DB::table('intelligence_tournament_runs')->where('run_id', $first['run_id'])->first())->toBe((array) $record);
    $this->assertDatabaseCount('intelligence_tournament_runs', 4);
    $this->assertDatabaseCount('tournament_comparison_cohorts', 1);
    $this->assertDatabaseCount('intelligence_tournaments', 1);
    $this->assertDatabaseEmpty('intelligence_heads');
    $this->artisan('trademinator:tournament-run', ['run' => $first['run_id'], '--report' => true])->assertSuccessful();
});

it('rejects tampered source and frozen payloads without publishing replacement results', function () {
    $manifest = IntelligenceFixtures::snapshot(120);
    $id = $manifest['dataset_id'];
    $service = app(TournamentComparison::class);
    $hash = $service->freeze($id, 100);
    $dir = app(DatasetStore::class)->directory($id);
    file_put_contents($dir.'/rows.jsonl', "{}\n", FILE_APPEND);
    expect(fn () => $service->freeze($id, 100))->toThrow(RuntimeException::class);
    expect($service->load($hash)['sampled_rows'])->toBe(100);
    DB::table('tournament_comparison_cohorts')->where('cohort_sha256', $hash)->update(['payload' => '{}']);
    expect(fn () => app(ResearchTournament::class)->runCohort($hash))->toThrow(RuntimeException::class, 'checksum');
    $this->assertDatabaseEmpty('intelligence_tournament_runs');
    $this->assertDatabaseEmpty('intelligence_tournaments');
});

it('retains a failed run manifest and prevents rewriting a terminal result', function () {
    $manifest = IntelligenceFixtures::snapshot(120);
    $report = app(ResearchTournament::class)->run($manifest['dataset_id'], 100);
    $cohort = app(TournamentComparison::class)->load($report['cohort_sha256']);
    $store = app(TournamentRunStore::class);
    $saved = DB::table('intelligence_tournament_runs')->where('run_id', $report['run_id'])->first();
    $runManifest = json_decode($saved->manifest, true, flags: JSON_THROW_ON_ERROR);
    $failedId = $store->begin($report['cohort_sha256'], $cohort, $runManifest);
    $store->fail($failedId, new RuntimeException('simulated worker failure'));
    $failed = DB::table('intelligence_tournament_runs')->where('run_id', $failedId)->first();
    expect($failed->status)->toBe('failed')
        ->and($failed->manifest_sha256)->toBe($saved->manifest_sha256)
        ->and($failed->report)->toBeNull();
    expect(fn () => $store->complete($failedId, $cohort, [...$report, 'run_id' => $failedId]))->toThrow(RuntimeException::class, 'active matching attempt');
    expect(fn () => $store->complete($report['run_id'], $cohort, $report))->toThrow(RuntimeException::class, 'active matching attempt');
    $store->fail($report['run_id'], new RuntimeException('late failure'));
    expect((array) DB::table('intelligence_tournament_runs')->where('run_id', $report['run_id'])->first())->toBe((array) $saved);
    expect(DB::table('intelligence_tournaments')->value('report'))->toBe($saved->report);
});

it('includes frozen comparison history in an explicit market purge without touching another market', function () {
    $manifest = IntelligenceFixtures::snapshot(120);
    $first = app(ResearchTournament::class)->run($manifest['dataset_id'], 100);
    $other = IntelligenceFixtures::snapshot(120);
    $dir = app(DatasetStore::class)->directory($other['dataset_id']);
    $other['symbol'] = 'ETH/USD';
    file_put_contents($dir.'/manifest.json', json_encode($other, JSON_THROW_ON_ERROR));
    DB::table('research_datasets')->where('dataset_id', $other['dataset_id'])->update(['manifest' => json_encode($other, JSON_THROW_ON_ERROR)]);
    $second = app(ResearchTournament::class)->run($other['dataset_id'], 100);
    $purge = app(MarketPurge::class);
    $plan = $purge->plan('kraken', 'BTC/USD');
    expect($plan['counts']['tournament_comparison_cohorts'])->toBe(1)
        ->and($plan['counts']['intelligence_tournament_runs'])->toBe(1);
    $purge->applyDatabase($plan);
    $this->assertDatabaseMissing('tournament_comparison_cohorts', ['cohort_sha256' => $first['cohort_sha256']]);
    $this->assertDatabaseMissing('intelligence_tournament_runs', ['run_id' => $first['run_id']]);
    $this->assertDatabaseHas('tournament_comparison_cohorts', ['cohort_sha256' => $second['cohort_sha256']]);
    $this->assertDatabaseHas('intelligence_tournament_runs', ['run_id' => $second['run_id']]);
});
