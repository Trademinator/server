<?php

use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\CommercialAudit;
use App\Domain\Commercial\CommercialHealth;
use App\Domain\Commercial\CommercialMonitor;
use App\Domain\Commercial\CreditLedger;
use App\Domain\Commercial\DocumentAcceptance;
use App\Domain\Commercial\MarketHours;
use App\Models\User;
use App\Notifications\CommercialNotice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/MarketHoursFixtures.php';

it('detects a lost scheduler heartbeat', function () {
    CommercialHealth::beat('scheduler');
    $this->travel(4)->minutes();
    $issue = collect(app(CommercialHealth::class)->inspect())->firstWhere('code', 'G2');
    expect($issue['severity'])->toBe('critical');
});
it('rejects broken attribution without editing evidence', function () {
    $user = User::factory()->create();
    marketHoursFund($user, 5);
    DB::table('commercial_credit_wallets')->update(['balance' => 2]);
    // Append inconsistent evidence in the in-memory test DB. Existing history stays immutable.
    $row = (array) DB::table('commercial_credit_entries')->first();
    $row['id'] = (string) Str::uuid7();
    $row['sequence'] = 2;
    $row['operation_key'] = 'orphan';
    $row['operation_hash'] = hash('sha256', 'orphan');
    $row['balance_after'] = 10;
    DB::table('commercial_credit_entries')->insert($row);
    app(CommercialMonitor::class)->run($user, 'financial');
    expect(DB::table('commercial_credit_wallets')->value('balance'))->toBe(2)
        ->and(DB::table('commercial_repairs')->count())->toBe(0)
        ->and(DB::table('commercial_credit_entries')->count())->toBe(2);
    $this->assertDatabaseHas('commercial_diagnostics', ['code' => 'B8', 'status' => 'review']);
});
it('records exhausted notification delivery', function () {
    $user = User::factory()->create();
    $key = 'mail:'.$user->getKey().':'.Str::uuid7();
    $n = new CommercialNotice('Test', 'Fixture', true, $key);
    expect($n->tries)->toBe(4)->and($n->backoff)->toBe([60, 300, 1800]);
    $n->failed(new RuntimeException('simulated mail outage'));
    expect(array_column(app(CommercialAudit::class)->inspect($user, 'emergency'), 'code'))->toContain('F9');
});
it('denies authorization with an unavailable policy database', function () {
    config(['client.enabled' => true]);
    $user = User::factory()->create();
    $key = 'tmk_'.Str::random(43);
    $user->clientApiKeys()->create(['label' => 'test', 'prefix' => substr($key, 0, 12), 'secret_hash' => hash('sha256', $key)]);
    $enabled = true;
    DB::connection()->beforeExecuting(function ($sql) use (&$enabled) {
        if ($enabled && str_contains($sql, 'emergency_config')) {
            throw new PDOException('Simulated policy DB connection failure');
        }
    });
    $this->withToken($key)->getJson('/api/v1/client/markets')->assertStatus(503)->assertJsonMissingPath('signal');
    $enabled = false;
});

it('starts a registered customer on free access without credits', function () {
    Validator::fakeDnsLookups();
    Notification::fake();
    $digest = DocumentAcceptance::class;
    $this->post('/register', ['accept' => ['terms' => $digest::digest('terms'), 'privacy' => $digest::digest('privacy')],
        'name' => 'F5 Customer', 'email' => 'f5@example.com', 'password' => 'F5#Acceptance2027', 'password_confirmation' => 'F5#Acceptance2027'])
        ->assertSessionHasNoErrors()->assertRedirect(route('dashboard', absolute: false));
    $this->assertAuthenticated();
    $user = auth()->user();
    expect(app(CommercialAccounts::class)->current($user)->type)->toBe('free')
        ->and(app(CreditLedger::class)->balance($user))->toBe(0);
});

it('keeps the same owner and paid end during a reconnect inside grace', function () {
    $this->travelTo('2027-02-01 12:00 UTC');
    $u = User::factory()->create();
    $s = marketHoursSubscription($u);
    marketHoursFund($u, 2);
    $hours = app(MarketHours::class);
    $id = (string) Str::uuid7();
    $paid = $hours->claim($u, $s->getKey(), $id)['markets'][0];
    $this->travel(3599)->seconds();
    $restored = $hours->heartbeat($u, $id)['markets'][0];
    expect($restored['paid_until'])->toBe($paid['paid_until'])
        ->and($restored['owned_by_this_instance'])->toBeTrue()
        ->and($restored['permissions']['intelligence'])->toBeTrue()
        ->and(DB::table('commercial_credit_entries')->where('kind', 'debit')->count())->toBe(1);
});
