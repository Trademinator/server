<?php

use App\Domain\Intelligence\ComparisonDigest;
use App\Domain\Intelligence\DistributedTournament;
use App\Domain\Intelligence\FairResearchTournament;
use App\Domain\Intelligence\FairShadowSession;
use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\OwnerTournamentReport;
use App\Domain\Intelligence\TournamentComparison;
use App\Domain\Research\DatasetStore;
use App\Jobs\EvaluateTournamentStep;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\IntelligenceFixtures;

beforeEach(function () {
    $root = sys_get_temp_dir().'/trademinator-owner-tournament-'.Str::uuid7();
    config([
        'research.path' => $root.'/research', 'intelligence.path' => $root.'/models', 'archive.root' => $root.'/archive',
        'queue.default' => 'database', 'intelligence.tournament.connection' => 'database',
        'intelligence.knn.min_train_size' => 36, 'intelligence.knn.test_size' => 12,
        'intelligence.knn.min_validation_rows' => 5, 'intelligence.knn.min_directional_predictions' => 1,
        'intelligence.patterns.enabled' => false, 'intelligence.horizon' => 2, 'intelligence.lookback' => 3,
        'intelligence.min_horizon_distance_observations' => 1, 'lead_lag.enabled' => false,
        'human_training.enabled' => false, 'exchange_fees.taker_overrides.kraken.rate' => 0.002,
    ]);
    Queue::fake();
    $this->travelTo('2024-01-01 04:05:00 UTC');
});

afterEach(function () {
    File::deleteDirectory(dirname(config('research.path')));
});

function tournamentOwner(): User
{
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->user_id]);

    return $owner;
}

function ownerTournamentSource(): array
{
    $source = IntelligenceFixtures::snapshot(240);
    $dir = app(DatasetStore::class)->directory($source['dataset_id']);
    $rows = array_map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR), file($dir.'/rows.jsonl'));
    IntelligenceFixtures::balanceMarket($rows);
    foreach ($rows as &$row) {
        $row['action_label_available_at_ms'] = $row['label_available_at_ms'];
    }
    unset($row);
    $bytes = implode('', array_map(fn ($row) => json_encode($row, JSON_THROW_ON_ERROR)."\n", $rows));
    $source['rows_sha256'] = hash('sha256', $bytes);
    $source['action_label_analysis'] = ['taker_fee' => 0.002, 'history_policy' => 'all_available_eligible_history', 'formula' => 'H=round(sum(d*freq)/sum(freq))'];
    file_put_contents($dir.'/rows.jsonl', $bytes);
    file_put_contents($dir.'/manifest.json', json_encode($source, JSON_THROW_ON_ERROR));
    DB::table('research_datasets')->where('dataset_id', $source['dataset_id'])->update(['manifest' => json_encode($source, JSON_THROW_ON_ERROR)]);

    return $source;
}

function finishOwnerTournament(string $id): void
{
    $service = app(DistributedTournament::class);
    $offset = 0;
    for ($tick = 0; $tick < 20; $tick++) {
        $service->dispatch();
        $jobs = Queue::pushed(EvaluateTournamentStep::class)->all();
        foreach (array_slice($jobs, $offset) as $job) {
            $job->handle($service);
        }
        $offset = count($jobs);
        if ($service->progress($id)['phase'] === 'completed') {
            break;
        }
    }
    expect(DB::table('intelligence_tournament_runs')->where('run_id', $id)->value('status'))->toBe('completed');
}

it('enforces verified owner access for every report and progress route', function () {
    $owner = tournamentOwner();
    $uuid = (string) Str::uuid7();
    $paths = ['/owner/tournaments', '/owner/tournaments/'.$uuid, '/owner/tournaments/'.$uuid.'/progress',
        '/owner/tournaments/shadow/'.$uuid, '/owner/tournaments/legacy/'.$uuid,
        '/owner/tournaments/compare?left='.$uuid.'&right='.(string) Str::uuid7()];
    foreach ($paths as $path) {
        $this->get($path)->assertRedirect('/login');
    }
    $this->actingAs(User::factory()->create());
    foreach ($paths as $path) {
        $this->get($path)->assertForbidden();
    }
    $owner->forceFill(['email_verified_at' => null])->save();
    $this->actingAs($owner)->get('/owner/tournaments')->assertRedirect('/verify-email');
    $owner->forceFill(['email_verified_at' => now()])->save();
    $this->actingAs($owner)->get('/owner/tournaments')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertSee('Tournament dashboard')->assertDontSee('Latest fair leaderboard');
    $this->get('/owner/tournaments/categories/market-action')->assertOk()->assertSee('No tournament attempts match.');
    foreach (array_slice($paths, 1) as $path) {
        $this->get($path)->assertNotFound();
    }
    $this->get('/owner/tournaments/not-a-uuid')->assertNotFound();
    $this->getJson('/owner/tournaments?direction=bad')->assertUnprocessable();
    $this->get('/owner/tournaments/categories/market-action?scope=legacy')->assertOk()->assertSee('No legacy reports match.');
    $this->get('/owner/tournaments/categories/market-action?scope=shadow')->assertOk()->assertSee('No fair shadow sessions match.');
});

it('renders live durable progress, then exact stored rankings, worker history, and paired forward evidence without writes', function () {
    $owner = tournamentOwner();
    $source = ownerTournamentSource();
    $model = app(IntelligenceTrainer::class)->train($source['dataset_id']);
    expect($model['status'])->toBe('ready');
    $hash = app(TournamentComparison::class)->freeze($source['dataset_id'], 240);
    $run = app(DistributedTournament::class)->start($hash);
    $this->actingAs($owner)->get('/owner/tournaments/categories/market-action')->assertOk()->assertSee($run)->assertSee('BTC/USD')->assertSee('73 scheduled steps terminal')->assertSee('Shadow decision pending');
    $this->get('/owner/tournaments/'.$run)->assertOk()->assertSee('Rankings pending')->assertSee('data-tournament-progress', false)
        ->assertSee('Frozen comparison cohort')->assertSee('Scoring window')->assertSee('All eligible history before each test')
        ->assertSee('Earliest training decision')->assertDontSee('lease_token');
    $this->getJson('/owner/tournaments/'.$run.'/progress')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('status', 'running')->assertJsonPath('progress.total', 73)->assertJsonPath('progress.completed', 0)
        ->assertJsonMissingPath('progress.lease_token');
    finishOwnerTournament($run);
    $stored = DB::table('intelligence_tournament_runs')->where('run_id', $run)->first();
    $report = json_decode($stored->report, true);
    $expected = $report['tasks']['action']['research_leader'] === 'weighted_knn'
        ? 'Shadow not required — retain incumbent' : 'Shadow required for replacement';
    $this->get('/owner/tournaments/categories/market-action?scope=history&q='.$run)->assertOk()->assertSee($expected);
    $this->get('/owner/tournaments/'.$run)->assertOk()->assertSee($expected)->assertSee('Relative holdout confirmation')
        ->assertSee('No minimum primary score or mandatory improvement margin')->assertSee('Outcome leaderboard')->assertSee('Action leaderboard')
        ->assertSee('Realized profit from completed sales')->assertSee('BTC held')->assertSee('Independent holdout')
        ->assertSee('Fit pointer matches stored digest')->assertSee('Worker participation')->assertSee('Frozen research thresholds')
        ->assertSee('Candidate parameters and fold evidence')->assertSee('Production promotion: not authorized')->assertSee($stored->report_sha256)
        ->assertDontSee('data-tournament-progress=', false)->assertDontSee('artifact_base64')->assertDontSee('lease_token');
    $this->get('/owner/tournaments/'.$run.'?target=action')->assertOk()->assertSee('Action leaderboard')->assertDontSee('Outcome leaderboard');
    $this->get('/owner/tournaments/'.$run.'?target=outcome')->assertOk()->assertSee('Outcome leaderboard')->assertDontSee('Action leaderboard');
    $this->get('/owner/tournaments/'.$run.'?step_kind=holdout')->assertOk()->assertSee('Step provenance &amp; attempts', false);
    $progress = $this->getJson('/owner/tournaments/'.$run.'/progress')->assertOk()->assertJsonPath('status', 'completed')->assertJsonPath('progress.completed', 84);
    expect(array_sum(array_column(app(OwnerTournamentReport::class)->workers($run), 'completed')))->toBe(84);
    $this->get('/owner/tournaments/categories/market-action?scope=history&cohort_sha256='.$hash)->assertOk()->assertSee($run);
    $this->get('/owner/tournaments/categories/market-action?scope=history&q=BTC%2FUSD&kind=fair&status=completed')->assertOk()->assertSee($run);
    $this->get('/owner/tournaments/categories/market-action?scope=history&q=NOT_A_MARKET')->assertOk()->assertDontSee($run);
    $this->get('/owner/tournaments/categories/market-action?scope=history&q=%25')->assertOk()->assertDontSee($run);
    $other = app(FairResearchTournament::class)->run($hash, 90, isolate: false);
    $otherId = $other['run_id'];
    $this->get('/owner/tournaments/categories/market-action?scope=history&cohort_sha256='.$hash)->assertOk()->assertSee('Compare attempts');
    $this->get('/owner/tournaments/compare?left='.$run.'&right='.$otherId)->assertOk()->assertSee('Both recorded candidate evaluation contracts match.')
        ->assertSee('Holdout score difference')->assertSee($otherId)->assertSee('0.00 pp');
    $this->getJson('/owner/tournaments/compare?left='.$run.'&right='.$run)->assertUnprocessable();
    $different = app(TournamentComparison::class)->freeze($source['dataset_id'], 120);
    $differentReport = app(FairResearchTournament::class)->run($different, 90, isolate: false);
    $this->get('/owner/tournaments/compare?left='.$run.'&right='.$differentReport['run_id'])->assertOk()
        ->assertSee('These attempts are not comparable.')->assertDontSee('Holdout score difference');

    // The report fixture has a confirmed leader and matching stored fitted bytes.
    expect($report['tasks']['action']['research_leader'])->not->toBeNull();
    $this->travelTo('2024-01-01 04:05:30 UTC');
    foreach (range(240, 255) as $minute) {
        IntelligenceFixtures::feature($minute, ($minute % 3) / 2);
    }
    $service = app(FairShadowSession::class);
    $id = $service->publish($run, 'outcome', 3, '5');
    $this->get('/owner/tournaments/'.$run)->assertOk()->assertSee('Shadow already active')->assertSee('Open active shadow session')->assertSee($id);
    $this->get('/owner/tournaments/categories/market-outcome?scope=history&q='.$run)->assertOk()->assertSee('Shadow already active');
    $this->travelTo('2024-01-01 04:06:10 UTC');
    expect($service->capture($id))->toBe(1);
    $this->travelTo('2024-01-01 04:08:10 UTC');
    expect($service->capture($id))->toBe(2);
    $this->travelTo('2024-01-01 04:12:00 UTC');
    expect($service->score($id))->toBe(5);
    $head = DB::table('intelligence_heads')->first();
    $this->get('/owner/tournaments/categories/market-outcome?scope=shadow')->assertOk()->assertSee($id)->assertSee('2/3')->assertSee('1 missed');
    $this->get('/owner/tournaments/'.$run)->assertOk()->assertSee($id);
    $this->get('/owner/tournaments/shadow/'.$id)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertSee('Paired paper-trading results')->assertSee('Maximum close-mark drawdown')->assertSee('Incomplete paired evidence')
        ->assertSee('Relative quality pending / unavailable')->assertSee('paired_evidence_incomplete')
        ->assertSee('Action Intelligence alone determines paper BUY, HOLD and SELL decisions.')
        ->assertSee('their paper actions are identical by design')
        ->assertSee('Each model starts with 1000 USD')->assertSee('Realized profit after fees')
        ->assertSee('Completed sales')->assertSee('Backup fills')->assertDontSee('Legacy all-in simulation')
        ->assertDontSee('Historical decision matrix policy')
        ->assertSee('Observation, label and price history')->assertSee('Pinned head still current')->assertSee('2/3')->assertSee('missed')->assertDontSee('active_key');
    $this->assertDatabaseCount('tournament_evaluated_fits', 8);
    $this->assertDatabaseCount('fair_shadow_observations', 3);
    $this->assertDatabaseCount('fair_shadow_labels', 2);
    $this->assertDatabaseHas('intelligence_heads', ['market_key' => $head->market_key, 'model_id' => $head->model_id]);
    $this->assertDatabaseEmpty('market_signals');
    $this->assertDatabaseEmpty('client_paper_accounts');
    expect(DB::table('intelligence_tournament_runs')->where('run_id', $run)->value('report_sha256'))->toBe($stored->report_sha256);

    DB::table('fair_shadow_observations')->where('session_id', $id)->where('status', 'paired')->update(['evidence_sha256' => str_repeat('0', 64)]);
    $this->get('/owner/tournaments/shadow/'.$id)->assertOk()->assertSee('Shadow evidence unavailable')->assertDontSee('Paired paper-trading results');

    DB::table('intelligence_tournament_runs')->where('run_id', $run)->update(['report_sha256' => str_repeat('0', 64)]);
    $this->get('/owner/tournaments/'.$run)->assertOk()->assertSee('Tournament evidence unavailable')->assertDontSee('Outcome leaderboard');
    $this->get('/owner/tournaments/categories/market-action?scope=history&q='.$run)->assertOk()->assertSee('No verified terminal ranking');
})->skip(fn () => extension_loaded('tensor'), 'Native tensor deterministic fitting is not qualified.');

it('displays full training counts without decoding the training vectors and detects changes to them', function () {
    $source = IntelligenceFixtures::snapshot(1000, period: '1h');
    $hash = app(TournamentComparison::class)->freeze($source['dataset_id'], 120);
    $run = app(DistributedTournament::class)->start($hash);
    $reports = app(OwnerTournamentReport::class);
    $detail = $reports->readRun($run);
    $summary = $reports->cohort($hash, $detail);
    expect($summary)->not->toHaveKey('rows')
        ->and($summary['sampled_rows'])->toBe(120)
        ->and($summary['targets']['action']['splits'][0]['train'])->toBeGreaterThan(120);

    $frozen = DB::table('tournament_comparison_cohorts')->where('cohort_sha256', $hash);
    $cohort = json_decode($frozen->value('payload'), true, flags: JSON_THROW_ON_ERROR);
    $cohort['rows'][120]['vector'][0] = 0.125;
    $frozen->update(['payload' => ComparisonDigest::encode($cohort)]);
    expect(fn () => $reports->cohort($hash, $detail))->toThrow(RuntimeException::class, 'checksum');
});

it('paginates immutable attempts, isolates latest per market, and shows legacy projections separately', function () {
    $owner = tournamentOwner();
    $source = ownerTournamentSource();
    $hash = app(TournamentComparison::class)->freeze($source['dataset_id'], 240);
    $service = app(TournamentComparison::class);
    $cohort = $service->load($hash);
    $m = app(FairResearchTournament::class)->manifest($hash, $cohort, null, 'distributed');
    $bytes = ComparisonDigest::encode($m);
    $market = ModelStore::marketKey('kraken', 'BTC/USD', '1m');
    $ids = [];
    for ($i = 0; $i < 14; $i++) {
        $id = (string) Str::uuid7();
        $ids[] = $id;
        DB::table('intelligence_tournament_runs')->insert(['run_id' => $id, 'dataset_id' => $source['dataset_id'],
            'market_key' => $market, 'cohort_sha256' => $hash, 'status' => 'failed',
            'manifest_sha256' => hash('sha256', $bytes), 'manifest' => $bytes,
            'failure' => 'DatabaseException: PRIVATE_SECRET', 'created_at' => now()->addSeconds($i), 'finished_at' => now()->addSeconds($i)]);
    }
    $legacy = ['version' => 'old-fixed', 'exchange' => 'kraken', 'symbol' => 'BTC/USD', 'period' => '1m', 'tasks' => ['action' => ['candidates' => ['weighted_knn' => ['score' => 0.9, 'walk_forward_mean' => 0.6, 'coverage' => 0.5, 'failed_gates' => []]]]]];
    DB::table('intelligence_tournaments')->insert(['dataset_id' => $source['dataset_id'], 'market_key' => $market, 'report' => json_encode($legacy), 'created_at' => now(), 'updated_at' => now()]);
    $this->actingAs($owner)->get('/owner/tournaments/categories/market-action')->assertOk()->assertSee($ids[13])->assertDontSee($ids[0])->assertSee('1 matching records');
    $this->get('/owner/tournaments/categories/market-action?scope=history')->assertOk()->assertSee('14 matching records')->assertSee($ids[13])->assertDontSee($ids[0]);
    $this->get('/owner/tournaments/categories/market-action?scope=history&page=2')->assertOk()->assertSee($ids[0])->assertDontSee($ids[13]);
    $this->get('/owner/tournaments/'.$ids[0])->assertOk()->assertDontSee('PRIVATE_SECRET');
    $this->get('/owner/tournaments/categories/market-action?scope=legacy')->assertOk()->assertSee('old-fixed')->assertDontSee($ids[13]);
    $this->get('/owner/tournaments/legacy/'.$source['dataset_id'])->assertOk()->assertSee('historical metrics only')->assertSee('90.00%')->assertSee('not an immutable fair comparison');
    DB::table('intelligence_tournament_runs')->where('run_id', $ids[0])->update(['manifest' => 'bad json']);
    $this->get('/owner/tournaments/categories/market-action?scope=history&q='.$ids[0])->assertOk()->assertSee('unavailable');
    $this->get('/owner/tournaments/'.$ids[0])->assertOk()->assertSee('Tournament evidence unavailable');
    $this->assertDatabaseCount('intelligence_tournament_runs', 14);
    $this->assertDatabaseEmpty('fair_shadow_sessions');
});
