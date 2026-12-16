<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;

function commercialPlanOwner(): User
{
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->user_id]);

    return $owner;
}

function commercialPlanInput(): array
{
    return [
        'revision' => 1, 'slug' => 'basic', 'status' => 'active', 'sort_order' => 3,
        'is_public' => 1, 'purchasable' => 1, 'market_slots' => 3, 'monthly_onboardings' => 3,
        'paper_trading' => 1, 'live_trading' => 1, 'grandfather_existing' => 1,
        'translations' => ['en' => ['name' => 'Basic', 'description' => 'Three markets', 'features' => "Paper trading\r\nLive access"]],
        'prices' => ['USD' => ['monthly' => '14.97', 'annual' => '164.67']],
    ];
}

beforeEach(function (): void {
    $this->withSession(['auth.password_confirmed_at' => time()]);
});

it('allows only the server owner to create or change plans', function (): void {
    commercialPlanOwner();
    $this->get(route('owner.commercial.plans.create'))->assertRedirectToRoute('login');
    $this->actingAs(User::factory()->create());

    $this->post(route('owner.commercial.plans.store'), [...commercialPlanInput(), 'slug' => 'unauthorized'])->assertForbidden();
    $this->put(route('owner.commercial.plans.update', DB::table('commercial_plans')->value('id')), commercialPlanInput())->assertForbidden();
    $this->assertDatabaseCount('commercial_plans', 8);
    $this->assertDatabaseCount('commercial_audit', 1);
});

it('creates an owner-only draft and escapes the translated copy in the editor', function (): void {
    $owner = commercialPlanOwner();
    $this->actingAs($owner)->get(route('owner.commercial.plans.create'))->assertOk()->assertSee('Create plan');
    $input = [...commercialPlanInput(), 'slug' => 'custom-plan', 'status' => 'draft'];
    $input['translations']['fr'] = ['name' => '<script>test()</script>'];

    $this->post(route('owner.commercial.plans.store'), $input)->assertRedirectToRoute('owner.commercial.index');

    $plan = DB::table('commercial_plans')->where('slug', 'custom-plan')->firstOrFail();
    $this->assertDatabaseHas('commercial_plans', ['id' => $plan->id, 'current_version' => 1, 'status' => 'draft']);
    $this->assertDatabaseHas('commercial_plan_versions', ['plan_id' => $plan->id, 'market_slots' => 3]);
    $this->assertDatabaseHas('commercial_audit', ['actor_id' => $owner->user_id, 'action' => 'plan.created']);
    $this->get(route('owner.commercial.plans.edit', $plan->id))->assertOk()
        ->assertSee('<script>test()</script>')->assertDontSee('<script>test()</script>', false);
    $this->getJson('/api/v1/plans/custom-plan')->assertNotFound();
});

it('appends immutable revisions for prices and entitlements and rejects stale edits', function (): void {
    $owner = commercialPlanOwner();
    $id = DB::table('commercial_plans')->where('slug', 'basic')->value('id');
    $url = route('owner.commercial.plans.update', $id);
    $this->actingAs($owner)->getJson('/api/v1/plans/basic')->assertJsonPath('plan.pricing.monthly', '14.97');
    $input = commercialPlanInput();
    $input['prices']['USD']['monthly'] = '16.00';
    $input['grandfather_existing'] = 0;

    $this->put($url, $input)->assertRedirectToRoute('owner.commercial.index');

    $this->assertDatabaseHas('commercial_plan_versions', ['plan_id' => $id, 'version' => 2, 'grandfather_existing' => false]);
    $this->assertDatabaseHas('commercial_audit', ['actor_id' => $owner->user_id, 'action' => 'plan.updated', 'revision' => 2]);
    $this->getJson('/api/v1/plans/basic')->assertOk()->assertJsonPath('plan.pricing.monthly', '16.00')
        ->assertJsonPath('plan.pricing.annual', '164.67')->assertJsonPath('plan.version', 2);
    $original = DB::table('commercial_plan_versions')->where('plan_id', $id)->where('version', 1)->value('prices');
    expect(json_decode($original, true)['USD']['monthly'])->toBe('14.97');

    $this->put($url, [...$input, 'market_slots' => 4])->assertSessionHasErrors('revision');
    $this->assertDatabaseCount('commercial_audit', 2);
    $this->put($url, [...$input, 'revision' => 2, 'market_slots' => 4])->assertRedirectToRoute('owner.commercial.index');
    $this->assertDatabaseHas('commercial_plan_versions', ['plan_id' => $id, 'version' => 2, 'market_slots' => 3]);
    $this->assertDatabaseHas('commercial_plan_versions', ['plan_id' => $id, 'version' => 3, 'market_slots' => 4]);
});

it('updates localized copy, display order and availability without revising terms', function (): void {
    $id = DB::table('commercial_plans')->where('slug', 'basic')->value('id');
    $url = route('owner.commercial.plans.update', $id);
    $input = [...commercialPlanInput(), 'sort_order' => 21, 'grandfather_existing' => 0];
    $input['translations']['es'] = ['name' => 'Básico'];
    $this->actingAs(commercialPlanOwner())->getJson('/api/v1/plans/basic')->assertOk();

    $this->put($url, $input)->assertRedirectToRoute('owner.commercial.index');

    $this->assertDatabaseHas('commercial_plans', ['id' => $id, 'sort_order' => 21, 'current_version' => 1]);
    $this->getJson('/api/v1/plans/basic?language=es')->assertOk()->assertJsonPath('plan.name', 'Básico')
        ->assertJsonPath('plan.description', 'Three markets')->assertJsonPath('plan.feature_descriptions', ['Paper trading', 'Live access']);
    $this->put($url, [...$input, 'revision' => 2, 'status' => 'discontinued'])->assertRedirectToRoute('owner.commercial.index');
    $this->getJson('/api/v1/plans/basic')->assertNotFound();
    $this->assertDatabaseCount('commercial_plan_versions', 8);
    $this->assertDatabaseHas('commercial_plan_versions', ['plan_id' => $id, 'grandfather_existing' => true]);
});

it('rejects invalid commercial terms without writing a revision', function (string $field, mixed $value, string $error): void {
    $id = DB::table('commercial_plans')->where('slug', 'basic')->value('id');
    $input = commercialPlanInput();
    data_set($input, $field, $value);

    $this->actingAs(commercialPlanOwner())->put(route('owner.commercial.plans.update', $id), $input)->assertSessionHasErrors($error);

    $this->assertDatabaseCount('commercial_audit', 1);
    $this->assertDatabaseCount('commercial_plan_versions', 8);
})->with([
    'rename slug' => ['slug', 'renamed', 'slug'],
    'unknown status' => ['status', 'upcoming', 'status'],
    'zero capacity' => ['market_slots', 0, 'market_slots'],
    'unsupported currency' => ['prices.EUR', ['monthly' => '7.00', 'annual' => '77.00'], 'prices'],
    'extra price keys' => ['prices.USD.token', 'secret', 'prices.USD'],
    'fractional cent' => ['prices.USD.monthly', '0.001', 'prices.USD.monthly'],
    'zero paid price' => ['prices.USD.annual', '0.00', 'prices.USD.annual'],
    'partial pricing' => ['prices.USD.annual', null, 'prices.USD.annual'],
    'no active price' => ['prices.USD', ['monthly' => null, 'annual' => null], 'prices'],
    'missing English' => ['translations.en.name', '', 'translations.en.name'],
]);

it('keeps the Free plan public, zero-priced and ineligible for live access', function (): void {
    $id = DB::table('commercial_plans')->where('slug', 'free')->value('id');
    $url = route('owner.commercial.plans.update', $id);
    $this->actingAs(commercialPlanOwner());
    $input = [...commercialPlanInput(), 'slug' => 'free', 'purchasable' => 0, 'live_trading' => 0];

    $this->put($url, $input)->assertSessionHasErrors('prices.USD.monthly');
    $input['prices']['USD'] = ['monthly' => '0.00', 'annual' => '0.00'];
    $this->put($url, [...$input, 'live_trading' => 1])->assertSessionHasErrors('status');
    $this->put($url, [...$input, 'is_public' => 0])->assertSessionHasErrors('status');

    $this->assertDatabaseCount('commercial_audit', 1);
});
