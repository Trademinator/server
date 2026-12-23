<?php

use App\Domain\Commercial\ClientPresence;
use App\Domain\Commercial\CommercialAudit;
use App\Domain\Commercial\CommercialMonitor;
use App\Domain\Commercial\CreditLedger;
use App\Domain\Commercial\Emergency;
use App\Domain\Commercial\MarketHours;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/MarketHoursFixtures.php';

beforeEach(function () {
    if (getenv('F2_LOCAL_REDIS') === '1') {
        config(['cache.default' => 'redis', 'cache.prefix' => 'f4-test:'.Str::random(10).':']);
        foreach (['default', 'cache'] as $connection) {
            config(["database.redis.$connection" => ['host' => '127.0.0.1', 'port' => 16383, 'database' => 0]]);
        }
    }
    $this->travelTo('2026-12-23 10:00:00 UTC');
    $this->u = $u = User::factory()->create();
    $this->sub = marketHoursSubscription($u);
    marketHoursFund($u, 100);
    $this->i = (string) Str::uuid7();
    $this->hours = app(MarketHours::class);
    $this->hours->claim($u, $this->sub->getKey(), $this->i);
    $this->travelTo('2026-12-23 10:50:00 UTC');
    app(ClientPresence::class)->touch($u, $this->i);
});
it('verifies all categories without creating repairs', function () {
    foreach (['financial', 'billing', 'payments', 'ownership', 'emergency'] as $group) {
        $findings = app(CommercialAudit::class)->inspect($this->u, $group);
        expect($findings)->toBe([]);
    }
    Queue::fake();
    app(CommercialMonitor::class)->schedule();
    expect(DB::table('commercial_repairs')->count())->toBe(0);
});
it('rebuilds only derived balances once', function () {
    DB::table('commercial_credit_wallets')->update(['balance' => 23]);
    DB::table('commercial_credit_lot_balances')->update(['remaining' => 23]);
    foreach ([1, 2] as $_) {
        app(CommercialMonitor::class)->run($this->u, 'financial');
    }
    expect(DB::table('commercial_credit_wallets')->value('balance'))->toBe(99)
        ->and(DB::table('commercial_credit_lot_balances')->value('remaining'))->toBe(99)
        ->and(DB::table('commercial_repairs')->count())->toBe(2)
        ->and(DB::table('commercial_credit_entries')->count())->toBe(2);
});
it('preserves continuous coverage only within the renewal window', function ($delay, $continuous) {
    $this->travelTo(now()->startOfHour()->addHour()->addSeconds($delay));
    expect($this->hours->scheduledRenew($this->u))->toBe(1)->and($this->hours->renew($this->u))->toBe(0);
    $row = DB::table('commercial_renewal_evidence')->orderByDesc('executed_at')->first();
    expect((bool) $row->continuous)->toBe($continuous)
        ->and(substr($row->executed_at, 0, 19))->toBe(now()->toDateTimeString())
        ->and(substr(DB::table('commercial_market_terms')->where('id', $row->term_id)->value('starts_at'), 0, 19))->toBe(($continuous ? now()->startOfHour() : now())->toDateTimeString());
})->with([[3, true], [60, true], [61, false]]);
it('limits implied permission to the first three seconds while locked', function () {
    $this->travelTo('2026-12-23 11:00:00 UTC');
    $lock = Emergency::store()->lock('commercial:renew:'.$this->u->getKey(), 65);
    $lock->get();
    foreach ([2, 3] as $delay) {
        $this->travelTo('2026-12-23 11:00:0'.$delay.' UTC');
        $this->hours->boundary($this->u, $this->i);
        $m = $this->hours->snapshot($this->u, $this->i)['markets'][0];
        expect($m['provisional'])->toBe($delay === 2)->and($m['permissions']['intelligence'])->toBe($delay === 2);
    }
    expect(DB::table('commercial_market_terms')->count())->toBe(1);
    $lock->release();
    $this->hours->boundary($this->u, $this->i);
    expect(DB::table('commercial_market_terms')->count())->toBe(2);
});

it('reports credits for 31 markets without modifying the ledger', function () {
    for ($n = 1; $n < 31; $n++) {
        $this->hours->claim($this->u, marketHoursSubscription($this->u, "TEST$n/USD")->getKey(), $this->i);
    }
    $this->travelTo('2026-12-23 12:00:05 UTC');
    app(ClientPresence::class)->touch($this->u, $this->i);
    $this->hours->renew($this->u);
    $cli = Artisan::class;
    expect($cli::call('trademinator:commercial-consumption', ['--user' => $this->u->email, '--json' => true]))->toBe(0);
    $report = json_decode($cli::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['summary']['markets'])->toHaveCount(31)->and($report['summary']['debits'])->toBe(62)->and($report['summary']['closing'])->toBe(38);
    $this->artisan('trademinator:commercial-doctor', ['--category' => 'financial', '--user' => $this->u->getKey()])->assertSuccessful();
    expect(DB::table('commercial_credit_entries')->count())->toBe(63);
});
it('compensates only fully documented outages exactly once', function (int $minutes) {
    for ($i = 0; $i < $minutes; $i++) {
        DB::table('commercial_availability')->insert(['market_id' => $this->sub->market_id, 'period' => '1h', 'minute' => now()->startOfHour()->addMinutes($i), 'available' => false]);
    }
    $this->travelTo('2026-12-23 11:05:00 UTC');
    foreach ([1, 2] as $_) {
        app(CommercialMonitor::class)->run($this->u, 'payments');
    }
    expect(DB::table('commercial_credit_wallets')->value('balance'))->toBe($minutes === 60 ? 100 : 99);
})->with([59, 60]);
it('requires owner and password confirmation for diagnostics', function () {
    $url = route('owner.commercial.diagnostics');
    $this->actingAs($this->u)->get($url)->assertForbidden();
    config(['operations.owner_uuid' => $this->u->getKey()]);
    $this->get($url)->assertRedirect(route('password.confirm'));
    $this->withSession(['auth.password_confirmed_at' => now()->timestamp])->get($url)->assertOk()->assertSee('Service health');
});

it('enforces the provisional deadline and restrictions through the Client API', function () {
    config(['client.enabled' => true]);
    $key = 'tmk_'.Str::random(43);
    $this->u->clientApiKeys()->create(['label' => 'test', 'prefix' => substr($key, 0, 12), 'secret_hash' => hash('sha256', $key)]);
    $this->withToken($key)->withHeader('X-Trademinator-Instance', $this->i);
    $this->travelTo('2026-12-23 11:00:01 UTC');
    $lock = Emergency::store()->lock('commercial:renew:'.$this->u->getKey(), 65);
    $lock->get();
    $url = '/api/v1/client/commercial?instance_id='.$this->i;
    $this->getJson($url)->assertOk()->assertJsonPath('markets.0.provisional', true)->assertJsonPath('meta.provisional_until', '2026-12-23T11:00:03Z');
    Emergency::issue($this->u->getKey(), 'SUSPEND_TRADING', 'test');
    $this->getJson($url)->assertForbidden()->assertJsonMissingPath('signal');
    $lock->release();
    expect(DB::table('commercial_market_terms')->count())->toBe(1);
});
it('does not backdate after new funding', function () {
    app(CreditLedger::class)->debit($this->u, 'spend', 99, 'Spend existing credits');
    $this->travelTo('2026-12-23 11:00:05 UTC');
    marketHoursFund($this->u, 10);
    $this->hours->renew($this->u);
    expect((bool) DB::table('commercial_renewal_evidence')->orderByDesc('executed_at')->value('continuous'))->toBeFalse();
});
