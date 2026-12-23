<?php

use App\Domain\Commercial\ClientCreditResponse;
use App\Domain\Commercial\ClientQuota;
use App\Domain\Commercial\Emergency;
use App\Domain\Commercial\MarketHours;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/../Support/MarketHoursFixtures.php';

beforeEach(function () {
    if (getenv('F2_LOCAL_REDIS') === '1') {
        config(['cache.default' => 'redis', 'cache.prefix' => 'f2-test:'.Str::random(10).':']);
        foreach (['default', 'cache'] as $connection) {
            config(["database.redis.$connection" => ['host' => '127.0.0.1', 'port' => 16383, 'database' => 0]]);
        }
    }
    config(['client.enabled' => true]);
    $this->person = User::factory()->create();
    $this->key = 'tmk_'.Str::random(43);
    $this->person->clientApiKeys()->create(['label' => 'test', 'prefix' => substr($this->key, 0, 12), 'secret_hash' => hash('sha256', $this->key)]);
    $this->instance = (string) Str::uuid7();
    $this->withToken($this->key)->withHeader('X-Trademinator-Instance', $this->instance);
});
it('denies a modified client even after a fabricated completion and key replacement', function () {
    $user = $this->person;
    $sub = marketHoursSubscription($user);
    marketHoursFund($user, 5);
    app(MarketHours::class)->claim($user, $sub->getKey(), $this->instance);
    $url = '/api/v1/client/markets/'.$sub->getKey();
    $this->getJson('/api/v1/client/markets')->assertOk();
    DB::transaction(fn () => Emergency::suspend($user->getKey(), 'PAYMENT_DISPUTE_OPENED', 'dispute'));
    $result = $this->getJson($url)->assertForbidden()->assertJsonMissingPath('market')->assertJsonPath('status', 403);
    $rule = collect($result->json('meta.instructions'))->firstWhere('action', 'CANCEL_MANAGED_ORDERS');
    expect($rule)->not->toBeNull();
    $body = ['id' => $rule['id'], 'state' => 'COMPLETED', 'instance_id' => $this->instance];
    foreach ([1, 2] as $retry) {
        $this->postJson('/api/v1/client/commercial/ack', $body)->assertOk();
    }
    $key = 'tmk_'.Str::random(43);
    $user->clientApiKeys()->create(['secret_hash' => hash('sha256', $key), 'label' => 'second', 'prefix' => substr($key, 0, 12)]);
    $this->withToken($key)->withHeader('X-Trademinator-Instance', (string) Str::uuid7())->postJson($url.'/replay/hypothetical', [])->assertForbidden()->assertJsonMissingPath('signal');
    $this->travel(61)->minutes();
    expect(app(MarketHours::class)->renew($user))->toBe(0);
    Emergency::release($user->getKey(), 'dispute');
    $this->getJson('/api/v1/client/markets')->assertOk();
});
it('does not allow other accounts to acknowledge controls', function () {
    $id = Emergency::issue(User::factory()->create()->getKey(), 'SUSPEND_ACCOUNT', 'OWNER_SUSPENSION');
    $this->postJson('/api/v1/client/commercial/ack', ['id' => $id, 'state' => 'COMPLETED', 'instance_id' => $this->instance])->assertNotFound();
});
it('provides only the limited recovery channel to a suspended account', function () {
    $this->person->forceFill(['suspended_at' => now()])->save();
    Emergency::suspend($this->person->getKey(), 'PAYMENT_DISPUTE_OPENED', 'dispute');
    $this->getJson('/api/v1/client/markets')->assertForbidden()->assertJsonCount(5, 'meta.instructions');
    $this->getJson('/api/v1/client/commercial/emergency?instance_id='.$this->instance)->assertOk()->assertJsonMissingPath('meta.credits')->assertJsonCount(5, 'meta.instructions');
    $this->assertDatabaseEmpty('commercial_client_instances');
});
it('filters denied response bodies and honours HTTP even with a conflicting signal', function (int $status) {
    $req = Request::create('/api/v1/client/markets');
    $response = app(ClientCreditResponse::class)->append($req, response()->json(['signal' => ['action' => 'buy', 'price' => 22], 'confidence' => 1, 'other' => ['action' => 'sell'], 'status' => 200], $status));
    expect($response->getData(true)['signal'])->toBe(['action' => 'none'])->and($response->getData(true)['status'])->toBe($status)->and($response->getContent())->not->toContain('buy', 'price', 'confidence', 'sell');
})->with([201, 202, 303, 400, 401, 403, 404, 409, 410, 419, 422, 429, 500, 503]);
it('limits scopes independently and protects owner changes', function () {
    $url = '/owner/commercial/emergency';
    $this->actingAs($this->person)->withSession(['auth.password_confirmed_at' => time()])->get($url)->assertForbidden();
    config(['operations.owner_uuid' => $this->person->getKey()]);
    $this->get($url)->assertOk()->assertSee('Requests per minute');
    $limits = array_replace(ClientQuota::DEFAULTS, ['general' => 1]);
    $this->post($url, ['operation' => 'limits', 'limits' => $limits])->assertRedirect();
    $this->getJson('/api/v1/client/markets')->assertOk()->assertHeader('X-RateLimit-Remaining', '0');
    $this->getJson('/api/v1/client/markets')->assertStatus(429)->assertHeader('Retry-After');
    $this->getJson('/api/v1/client/commercial/emergency?instance_id='.$this->instance)->assertOk();
    if (getenv('F2_LOCAL_REDIS') === '1') {
        $redis = Emergency::store()->getStore();
        expect((int) $redis->connection()->get($redis->getPrefix().'client-api'.sha1($this->person->getKey())))->toBe(2);
    }
    expect(ClientQuota::quota(ClientQuota::DEFAULTS, 'general', 31))->toBe(492);
});
it('isolates exchange and market controls and leaves unrelated markets available', function () {
    $sub = marketHoursSubscription($this->person);
    $other = marketHoursSubscription($this->person, 'BTC/USD');
    marketHoursFund($this->person, 3);
    app(MarketHours::class)->claim($this->person, $other->getKey(), $this->instance);
    Emergency::issue(null, 'DELIST_MARKET', 'EXCHANGE_DELISTING', exchange: 'bitso', symbol: 'XRP/USD');
    $this->getJson('/api/v1/client/markets/'.$sub->getKey())->assertStatus(410);
    $this->getJson('/api/v1/client/markets/'.$other->getKey())->assertOk();
    $this->getJson('/api/v1/client/markets/'.Str::uuid7())->assertNotFound();
});
it('supersedes warmed permissions even if invalidation fails', function () {
    $id = $this->person->getKey();
    $before = Emergency::version();
    expect(Emergency::rules($id))->toBe([]);
    expect(Emergency::store()->has("f2:rules:$before:$id"))->toBeTrue();
    Emergency::issue($id, 'SUSPEND_TRADING', 'SECURITY_REVIEW');
    Emergency::store()->put("f2:rules:$before:$id", [], 300);
    $this->getJson('/api/v1/client/markets')->assertForbidden();
    Emergency::store()->forget('f2:rules:'.Emergency::version().':'.$id);
    $this->getJson('/api/v1/client/markets')->assertForbidden();
});
it('resolves only visible exchange and pair combinations and redirects stale readers safely', function () {
    marketHoursSubscription($this->person);
    $path = '/api/v1/client/markets?';
    foreach (['exchange=invalid' => 'EXCHANGE_NOT_FOUND', 'symbol=INVALID/USD' => 'PAIR_NOT_FOUND', 'exchange=bitso&symbol=INVALID/USD' => 'MARKET_NOT_FOUND'] as $query => $code) {
        $this->getJson($path.$query)->assertNotFound()->assertJsonPath('error.code', $code)->assertJsonMissingPath('markets');
    }
    $this->getJson($path.'exchange=bitso&symbol=XRP/USD')->assertOk()->assertJsonCount(1, 'markets');
    $this->getJson('/api/v1/client/commercial?instance_id='.$this->instance.'&revision=99')->assertStatus(303)->assertHeader('Location', '/api/v1/client/entitlements')->assertJsonPath('code', 'REFRESH_ENTITLEMENTS')->assertJsonMissingPath('signal');
});
it('reads current restrictions during cache failure', function () {
    Emergency::issue($this->person->getKey(), 'SUSPEND_TRADING', 'SECURITY_REVIEW');
    config(['cache.default' => 'missing']);
    $this->getJson('/api/v1/client/markets')->assertForbidden()->assertJsonMissingPath('markets');
});
it('carries unresolved holds through the migration and queues cancellation for an offline instance', function () {
    $sub = marketHoursSubscription($this->person);
    marketHoursFund($this->person, 5);
    app(MarketHours::class)->claim($this->person, $sub->getKey(), $this->instance);
    DB::table('commercial_dispute_holds')->insert(['user_id' => $this->person->getKey(), 'held_at' => now()]);
    $migration = require database_path('migrations/2026_12_23_114419_create_emergency_controls.php');
    $migration->down();
    $migration->up();
    $this->assertDatabaseHas('emergency_receipts', ['instance_id' => $this->instance, 'state' => 'PENDING']);
    Emergency::release($this->person->getKey(), 'dispute');
    $this->getJson('/api/v1/client/commercial/emergency?instance_id='.$this->instance)->assertOk()->assertJsonCount(1, 'meta.instructions')->assertJsonPath('meta.instructions.0.action', 'CANCEL_MANAGED_ORDERS');
});
it('permits only recovery traffic on a time limited closure key', function () {
    $this->person->clientApiKeys()->update(['revoked_at' => now(), 'emergency_until' => now()->addDays(7)]);
    $this->getJson('/api/v1/client/markets')->assertUnauthorized();
    $this->getJson('/api/v1/client/commercial/emergency?instance_id='.$this->instance)->assertOk()->assertJsonMissingPath('meta.credits');
    $this->travel(8)->days();
    $this->getJson('/api/v1/client/commercial/emergency?instance_id='.$this->instance)->assertUnauthorized();
});
it('revokes ownership from the owner panel and requires a new claim after release', function () {
    $sub = marketHoursSubscription($this->person);
    marketHoursFund($this->person, 3);
    app(MarketHours::class)->claim($this->person, $sub->getKey(), $this->instance);
    $owner = User::factory()->create();
    config(['operations.owner_uuid' => $owner->getKey()]);
    $url = '/owner/commercial/emergency';
    $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()])
        ->post($url, ['operation' => 'issue', 'action' => 'REVOKE_MARKET_OWNERSHIP', 'exchange' => 'bitso', 'symbol' => 'XRP/USD', 'user_id' => $this->person->getKey(), 'confirm' => '1', 'reason' => 'SECURITY_REVIEW'])->assertSessionHasNoErrors();
    $id = DB::table('emergency_controls')->where('user_id', $this->person->getKey())->value('id');
    expect($id)->not->toBeNull();
    $this->post($url, ['operation' => 'release', 'id' => $id])->assertSessionHasNoErrors();
    $this->assertDatabaseHas('commercial_market_access', ['user_id' => $this->person->getKey(), 'instance_id' => null, 'state' => 'stopped']);
    expect(Emergency::rules($this->person->getKey()))->toBe([]);
});
