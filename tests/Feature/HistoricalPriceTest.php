<?php

use App\Domain\Commercial\Emergency;
use App\Models\Ticker;
use App\Models\User;
use Illuminate\Support\Str;

it('serves only completed historical valuations to eligible users without subscriptions', function () {
    config(['client.enabled' => true]);
    $url = '/api/v1/client/historical-prices';
    $user = User::factory()->create();
    $key = 'tmk_'.Str::random(43);
    $user->clientApiKeys()->create(['label' => 'basis', 'prefix' => substr($key, 0, 12), 'secret_hash' => hash('sha256', $key)]);
    $t = 1700000040000;
    foreach ([-60000 => '1.234567890123456789012345', 0 => '99'] as $delta => $price) {
        Ticker::query()->create(['exchange' => 'kraken', 'symbol' => 'BTC/USD', 'period' => '1m', 'microtimestamp' => $t + $delta,
            'payload' => json_encode(['open' => '1', 'high' => '100', 'low' => '1', 'close' => $price, 'volume' => '10'])]);
    }
    $p = ['exchange' => 'kraken', 'symbol' => 'BTC/USD', 'at_ms' => $t + 12345];
    $batch = ['points' => [$p, ['symbol' => 'ETH/USD'] + $p]];
    $this->postJson($url, $batch)->assertUnauthorized();
    $this->withToken($key)->postJson($url, $batch)->assertOk()
        ->assertJsonPath('points.0.observation.price', '1.234567890123456789012345')
        ->assertJsonPath('points.0.observation.end_ms', $t)->assertJsonPath('points.1.observation', null);
    $this->postJson($url, ['points' => array_fill(0, 33, $p)])->assertStatus(422);
    $this->postJson($url, ['points' => [['at_ms' => now()->getTimestampMs() + 60000] + $p]])->assertStatus(422);
    Emergency::issue($user->getKey(), 'SUSPEND_MARKET', 'EXCHANGE_MAINTENANCE', exchange: 'kraken', symbol: 'ETH/USD');
    $this->postJson($url, $batch)->assertForbidden();
    $this->postJson($url, ['points' => [$p]])->assertOk();
    $user->forceFill(['suspended_at' => now()])->save();
    $this->postJson($url, $batch)->assertForbidden();
});
