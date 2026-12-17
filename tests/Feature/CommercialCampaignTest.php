<?php

use App\Domain\Commercial\CreditLedger;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->owner = User::factory()->create();
    config(['operations.owner_uuid' => $this->owner->getKey()]);
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => time()]);
    $this->campaign = ['name' => 'Launch', 'code' => 'WELCOME', 'reason' => 'Launch offer', 'credits' => 50, 'global_limit' => 2, 'user_limit' => 1,
        'starts_at' => now('UTC')->subDay()->format('Y-m-d\TH:i'), 'ends_at' => now('UTC')->addDay()->format('Y-m-d\TH:i')];
    $this->redeem = ['code' => 'welcome', 'request_id' => (string) Str::uuid()];
});

it('enforces redemption caps and replays without reissuing', function () {
    $this->post(route('owner.commercial.credits.create'), $this->campaign)->assertSessionHasNoErrors();
    $this->get(route('owner.commercial.credits'))->assertOk()->assertSee('WELCOME');
    $this->post(route('credits.redeem'), $this->redeem)->assertSessionHasNoErrors();
    $this->post(route('credits.redeem'), $this->redeem)->assertSessionHasNoErrors();
    $this->post(route('credits.redeem'), ['request_id' => (string) Str::uuid()] + $this->redeem)->assertSessionHasErrors('code');
    $this->actingAs(User::factory()->create())->post(route('credits.redeem'), $this->redeem)->assertSessionHasNoErrors();
    $this->actingAs(User::factory()->create())->post(route('credits.redeem'), $this->redeem)->assertSessionHasErrors('code');
    expect(DB::table('commercial_redemptions')->count())->toBe(2);
    $this->travel(3)->days();
    expect(app(CreditLedger::class)->balance($this->owner))->toBe(50);
});

it('enforces registration date and auditable disable', function () {
    $this->post(route('owner.commercial.credits.create'), ['new_only' => 1] + $this->campaign)->assertSessionHasNoErrors();
    $old = User::factory()->create(['created_at' => now()->subWeek()]);
    $this->actingAs($old)->post(route('credits.redeem'), $this->redeem)->assertSessionHasErrors('code');
    $this->actingAs($this->owner)->post(route('owner.commercial.credits.disable', DB::table('commercial_campaigns')->value('id')), ['reason' => 'Closed'])->assertSessionHasNoErrors();
    $this->post(route('credits.redeem'), $this->redeem)->assertSessionHasErrors('code');
    expect(DB::table('commercial_credit_entries')->count())->toBe(0);
});

it('grants atomically, records actor and reason and reconciles split debits', function () {
    $other = User::factory()->create();
    $grant = ['recipients' => $other->email."\n".$this->owner->email, 'request_id' => (string) Str::uuid(), 'reason' => 'Private audit text', 'credits' => 30];
    $url = route('owner.commercial.credits.grant');
    $this->post($url, ['recipients' => $other->email.',missing@example.test'] + $grant)->assertSessionHasErrors('recipients');
    expect(DB::table('commercial_credit_entries')->count())->toBe(0);
    foreach ([1, 2] as $i) {
        $this->post($url, $grant)->assertSessionHasNoErrors();
    }
    expect(DB::table('commercial_credit_entries')->where('actor_id', $this->owner->getKey())->where('reason', $grant['reason'])->count())->toBe(2);
    $ledger = app(CreditLedger::class);
    $ledger->issue($other, 'second', 10, ['origin' => 'promotion', 'reference' => 'second'], 'Promo');
    $ledger->debit($other, 'use', 15, 'Usage');
    $this->actingAs($other)->get(route('credits.statement'))->assertOk()->assertSee('+25 credits')->assertDontSee('Private audit text');
    $csv = $this->get(route('credits.statement', ['format' => 'csv', 'kind' => 'debit']))->streamedContent();
    expect($csv)->toContain('promotion,-10')->toContain('owner_grant,-5')->not->toContain('Private audit text');
    $this->post($url, $grant)->assertForbidden();
    $this->get(route('owner.commercial.credits'))->assertForbidden();
});

it('exports owner comparisons in CSV and PDF', function () {
    $url = route('owner.commercial.credits');
    expect($this->get($url.'?format=csv')->streamedContent())->toContain('New accounts');
    $this->get($url.'?format=pdf')->assertOk()->assertHeader('Content-Type','application/pdf')->assertSee('%PDF-',false);
});

it('rejects early and expired codes and rolls back a batch on a frozen wallet', function () {
    $this->post(route('owner.commercial.credits.create'), $this->campaign)->assertSessionHasNoErrors();
    $this->travel(-2)->days();
    $this->post(route('credits.redeem'), $this->redeem)->assertSessionHasErrors('code');
    $this->travel(4)->days();
    $this->post(route('credits.redeem'), $this->redeem)->assertSessionHasErrors('code');
    $this->travelBack();
    $frozen = User::factory()->create(['suspended_at' => now()]);
    $this->post(route('owner.commercial.credits.grant'), [
        'recipients' => $this->owner->email.','.$frozen->email, 'credits' => 10,
        'reason' => 'Beta', 'request_id' => (string) Str::uuid(),
    ])->assertSessionHasErrors('credits');
    expect(DB::table('commercial_credit_entries')->count())->toBe(0);
});
