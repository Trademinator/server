<?php

use App\Domain\Commercial\ClientPresence;
use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\CreditCoverage;
use App\Domain\Commercial\CreditWarnings;
use App\Domain\Commercial\Emergency;
use App\Domain\Commercial\MarketHours;
use App\Domain\Commercial\MarketReadiness;
use App\Models\User;
use App\Notifications\CommercialNotice;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/MarketHoursFixtures.php';

beforeEach(function () {
    if (getenv('F3_LOCAL_REDIS') === '1') {
        config(['cache.default' => 'redis', 'cache.prefix' => 'f3-test:'.Str::random(12).':']);
        foreach (['default', 'cache'] as $connection) {
            config(["database.redis.$connection" => ['host' => '127.0.0.1', 'port' => 16384, 'database' => 0]]);
        }
    }
    $this->travelTo('2026-12-23 10:00:00 UTC');
    $this->customer = User::factory()->create();
    $this->device = (string) Str::uuid7();
    $this->hours = app(MarketHours::class);
    $this->warnings = app(CreditWarnings::class);
    $this->forecast = app(CreditCoverage::class);
    $this->codes = fn () => $this->customer->notifications()->reorder('created_at')->get()->pluck('data.code')->filter()->values()->all();
});
it('computes exact first and last paid coverage for 31 simultaneous renewals', function (int $balance, int $first, int $last, int $affected) {
    $now = now()->timestamp;
    $markets = array_map(fn ($i) => ['due' => $now + 3600, 'next' => $now + 7200, 'name' => 'M'.$i], range(1, 31));
    $result = CreditCoverage::project($markets, $balance);
    expect($result)->toMatchArray(['first_at' => $now + $first * 3600, 'last_at' => $now + $last * 3600, 'affected' => $affected, 'first_market' => 'M'.(32 - $affected)]);
})->with([[0, 1, 1, 31], [1, 1, 2, 30], [30, 1, 2, 1], [31, 2, 2, 31], [62, 3, 3, 31], [650, 21, 22, 1]]);
it('matches a chronological simulation across staggered renewals and large balances', function () {
    $start = now()->timestamp;
    foreach (range(0, 45) as $balance) {
        $markets = [];
        $expiry = [];
        foreach ([3, 1, 2, 1, 4] as $i => $offset) {
            $at = $start + $offset * 3600;
            $markets[] = ['due' => $at, 'next' => $at + 3600, 'name' => 'market'.$i];
            $expiry[] = $at;
        }
        $left = $balance;
        while (true) {
            $first = min($expiry);
            $missed = [];
            foreach ($expiry as $i => $at) {
                if ($at === $first) {
                    if ($left > 0) {
                        $left--;
                        $expiry[$i] += 3600;
                    } else {
                        $missed[] = $i;
                    }
                }
            }
            if ($missed) {
                break;
            }
        }
        expect(CreditCoverage::project($markets, $balance))->toMatchArray(['first_at' => $first, 'last_at' => max($expiry), 'affected' => count($missed), 'first_market' => 'market'.$missed[0]]);
    }
    expect(CreditCoverage::project($markets, 1000000000)['first_at'])->toBeNull();
});
it('alerts once across instances and survives small top ups, cache loss and partial exhaustion', function () {
    Notification::fake();
    $u = $this->customer;
    $a = $this->device;
    $b = (string) Str::uuid7();
    $one = marketHoursSubscription($u);
    $two = marketHoursSubscription($u, 'BTC/USD');
    marketHoursFund($u, 3);
    $this->hours->claim($u, $one->getKey(), $a);
    $this->hours->claim($u, $two->getKey(), $b);
    $this->mock(MarketReadiness::class)->shouldReceive('ready')->andReturnTrue();
    app(CommercialAccounts::class)->setFallback($u, $two->market_id);
    $this->warnings->check($u);
    $this->warnings->check($u);
    $covered = $this->warnings->snapshot($u, $b);
    expect($covered['notice']['code'])->toBe('CREDITS_CRITICAL')
        ->and($covered['first_market'])->toBe('bitso · XRP/USD')
        ->and($this->warnings->snapshot($u, $a))->not->toHaveKey('notice');
    $this->travel(1)->hour();
    foreach ([$a, $b] as $device) {
        app(ClientPresence::class)->touch($u, $device);
    }
    $this->artisan('trademinator:commercial-renew-hours')->assertSuccessful();
    $this->warnings->check($u);
    expect(($this->codes)())->toBe(['CREDITS_CRITICAL', 'CREDITS_PARTIAL_EXHAUSTION']);
    $this->travel(1)->hour();
    foreach ([$a, $b] as $device) {
        app(ClientPresence::class)->touch($u, $device);
    }
    $this->warnings->check($u);
    expect(($this->codes)())->toBe(['CREDITS_CRITICAL', 'CREDITS_PARTIAL_EXHAUSTION', 'CREDITS_EXHAUSTED']);
    marketHoursFund($u, 1);
    $this->hours->renew($u);
    $this->warnings->check($u);
    expect(($this->codes)())->toBe(['CREDITS_CRITICAL', 'CREDITS_PARTIAL_EXHAUSTION', 'CREDITS_EXHAUSTED']);
    marketHoursFund($u, 1);
    $this->hours->renew($u);
    $this->warnings->check($u);
    $this->warnings->check($u);
    expect(($this->codes)())->toBe(['CREDITS_CRITICAL', 'CREDITS_PARTIAL_EXHAUSTION', 'CREDITS_EXHAUSTED', 'CREDITS_RESTORED']);
    Notification::assertSentToTimes($u, CommercialNotice::class, 4);
});
it('respects optional channels while persisting all levels and rearming only after the margin', function () {
    Notification::fake();
    $u = $this->customer;
    $device = $this->device;
    DB::table('commercial_notice_preferences')->insert(['user_id' => $u->getKey(), 'credit_advisory' => false, 'credit_warning' => false, 'updated_at' => now()]);
    $sub = marketHoursSubscription($u);
    marketHoursFund($u, 72);
    $this->hours->claim($u, $sub->getKey(), $device);
    $this->warnings->check($u);
    marketHoursFund($u, 1);
    $this->warnings->check($u);
    foreach ([1, 48, 23] as $hours) {
        $this->travel(1)->hour();
        app(ClientPresence::class)->touch($u, $device);
        for ($i = 0; $i < $hours; $i++) {
            if ($i > 0) {
                $this->travel(1)->hour();
                app(ClientPresence::class)->touch($u, $device);
            }
            $this->hours->renew($u);
        }
        $this->warnings->check($u);
    }
    expect(($this->codes)())->toBe(['CREDITS_ADVISORY', 'CREDITS_WARNING', 'CREDITS_CRITICAL']);
    Notification::assertSentToTimes($u, CommercialNotice::class, 1);
    Notification::assertSentTo($u, CommercialNotice::class, fn ($n, $channels) => $channels === ['mail'] && str_contains($n->title, 'One hour'));
});
it('returns unknown for never funded, suspended and offline users and handles a partial hour bonus', function () {
    $this->travel(15)->minutes();
    $u = $this->customer;
    $sub = marketHoursSubscription($u);
    $this->hours->claim($u, $sub->getKey(), $this->device);
    $this->warnings->check($u);
    expect(($this->codes)())->toBe([]);
    expect($this->forecast->forecast($u)['first_at'])->toBeNull();
    marketHoursFund($u, 1);
    $before = $this->forecast->forecast($u);
    expect($before['first_at'])->toBe(now()->startOfHour()->addHours(2)->timestamp);
    $this->hours->renew($u);
    expect($this->forecast->forecast($u)['first_at'])->toBe($before['first_at']);
    Emergency::issue($u->getKey(), 'SUSPEND_RENEWALS', 'SECURITY_REVIEW');
    expect($this->forecast->forecast($u)['renewing'])->toBe(0);
    Emergency::release($u->getKey(), 'owner');
    expect($this->forecast->forecast($u)['renewing'])->toBe(1);
    $this->travel((int) config('commercial.offline_grace_seconds'))->seconds();
    expect($this->forecast->forecast($u)['first_at'])->toBeNull();
});
it('delivers a forecast through the API and dashboard while keeping notices out of failure responses', function () {
    Notification::fake();
    config(['client.enabled' => true]);
    $u = $this->customer;
    $sub = marketHoursSubscription($u);
    marketHoursFund($u, 24);
    $this->hours->claim($u, $sub->getKey(), $this->device);
    $this->artisan('trademinator:commercial-renew-hours')->assertSuccessful();
    $key = 'tmk_'.Str::random(43);
    $u->clientApiKeys()->create(['label' => 'F3', 'prefix' => substr($key, 0, 12), 'secret_hash' => hash('sha256', $key)]);
    $path = '/api/v1/client/commercial?instance_id='.$this->device;
    $this->withToken($key)->withHeader('X-Trademinator-Instance', $this->device)->getJson($path)
        ->assertOk()->assertJsonPath('coverage.first_at', now()->addDay()->timestamp)
        ->assertJsonPath('coverage.notice.code', 'CREDITS_WARNING')->assertJsonMissingPath('coverage.leader');
    $this->actingAs($u)->get(route('subscription.index'))->assertOk()
        ->assertSee('First loss of paid access')->assertSee('End of all paid access')->assertSee('One day or less of full market coverage');
    $this->post(route('settings.notices'), ['coverage_preferences' => 1, 'credit_advisory' => 1])->assertRedirect();
    $this->assertDatabaseHas('commercial_notice_preferences', ['user_id' => $u->getKey(), 'credit_advisory' => true, 'credit_warning' => false, 'credit_restored' => false]);
    Emergency::issue($u->getKey(), 'SUSPEND_TRADING', 'SECURITY_REVIEW');
    $this->getJson($path)->assertForbidden()->assertJsonMissingPath('coverage');
});
it('invalidates warmed forecasts on funding and preserves history through cache failure', function () {
    Notification::fake();
    $u = $this->customer;
    $sub = marketHoursSubscription($u);
    marketHoursFund($u, 24);
    $this->hours->claim($u, $sub->getKey(), $this->device);
    $this->warnings->check($u);
    $before = $this->forecast->forecast($u);
    marketHoursFund($u, 2);
    $this->warnings->check($u);
    $after = $this->forecast->forecast($u);
    expect($after['first_at'] - $before['first_at'])->toBe(7200);
    config(['cache.default' => 'unavailable']);
    expect($this->forecast->forecast($u))->toBe($after);
    $this->travel(1)->hour();
    app(ClientPresence::class)->touch($u, $this->device);
    $this->hours->renew($u);
    $this->travel(1)->hour();
    app(ClientPresence::class)->touch($u, $this->device);
    $this->warnings->check($u);
    $this->warnings->check($u);
    expect(($this->codes)())->toBe(['CREDITS_WARNING', 'CREDITS_WARNING']);
});
