<?php

use App\Domain\Commercial\CreditLedger;
use App\Domain\Commercial\DocumentAcceptance;
use App\Domain\Commercial\MarketHours;
use App\Domain\Commercial\PaidAvailability;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/MarketHoursFixtures.php';

it('requires continuous failure evidence and compensates a paid term once', function (int $minutes, bool $healthy, int $expected) {
    $this->travelTo('2026-12-17 10:00:00 UTC');
    $user = User::factory()->create();
    $sub = marketHoursSubscription($user);
    marketHoursFund($user, 1);
    app(MarketHours::class)->claim($user, $sub->getKey(), (string) Str::uuid7());
    for ($i = 0; $i < $minutes; $i++) {
        DB::table('commercial_availability')->insert(['market_id' => $sub->market_id,
            'period' => '1h', 'minute' => now('UTC')->addMinutes($i), 'available' => $healthy && $i === 20]);
    }
    $this->travel(1)->hours();
    app(PaidAvailability::class)->reconcile();
    app(PaidAvailability::class)->reconcile();
    expect(app(CreditLedger::class)->balance($user))->toBe($expected);
    $this->assertDatabaseCount('commercial_term_reviews', 1);
})->with([[60, false, 1], [59, false, 0], [60, true, 0], [0, false, 0]]);

it('keeps paper access and allows stop before acceptance', function () {
    $user = User::factory()->create();
    $sub = marketHoursSubscription($user);
    marketHoursFund($user, 2);
    $hours = app(MarketHours::class);
    $instance = (string) Str::uuid7();
    $market = $hours->claim($user, $sub->getKey(), $instance)['markets'][0];
    expect($market['permissions']['live_trading'])->toBeFalse()
        ->and($market['permissions']['paper_trading'])->toBeTrue();
    $hours->stop($user, $market['id'], $instance, 'stopped', false);
    $accept = collect(DocumentAcceptance::DOCUMENTS)->map(fn ($text) => hash('sha256', $text))->all();
    $this->actingAs($user)->post(route('settings.disclosures'), ['accept' => [...$accept, 'risk' => 'obsolete']])->assertSessionHasErrors('accept.risk');
    $this->assertDatabaseCount('commercial_acceptances', 0);
    $this->post(route('settings.disclosures'), ['accept' => $accept])->assertSessionHasNoErrors();
    expect(DocumentAcceptance::current($user, DocumentAcceptance::LIVE))->toBeTrue()
        ->and($hours->snapshot($user, $instance)['markets'][0]['permissions']['live_trading'])->toBeFalse();
});

it('requires acknowledgment and forfeits credits without waiting for orders', function () {
    Notification::fake();
    $user = User::factory()->create();
    marketHoursFund($user, 5);
    $this->actingAs($user)->delete('/settings/profile', ['password' => 'password'])->assertSessionHasErrors('orders_acknowledged');
    expect(app(CreditLedger::class)->balance($user))->toBe(5);
    $this->delete('/settings/profile', ['password' => 'password', 'orders_acknowledged' => '1'])->assertRedirect('/');
    expect(app(CreditLedger::class)->balance($user))->toBe(0);
    $this->artisan('trademinator:commercial-purge')->assertSuccessful();
    expect($user->fresh()->email)->toEndWith('@deleted.invalid');
});
