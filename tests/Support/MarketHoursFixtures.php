<?php

use App\Domain\Commercial\CreditLedger;
use App\Domain\Commercial\MarketReadiness;
use App\Models\Exchange;
use App\Models\Market;
use App\Models\MarketSubscription;
use App\Models\User;
use Illuminate\Support\Str;

function marketHoursSubscription(User $user, string $symbol = 'XRP/USD', string $exchange = 'bitso', bool $assumeReady = true): MarketSubscription
{
    // Billing fixtures represent markets that have already passed model validation.
    if ($assumeReady && ! app()->bound(MarketReadiness::class)) {
        app()->instance(MarketReadiness::class, Mockery::mock(MarketReadiness::class)->makePartial()
            ->shouldReceive('ready')->andReturnTrue()->getMock());
    }
    $venue = Exchange::query()->firstOrCreate(['class' => $exchange], ['name' => $exchange, 'config' => '{}']);
    $market = Market::query()->firstOrCreate(['exchange_id' => $venue->getKey(), 'symbol' => $symbol], ['tick_size' => '0.01']);

    return MarketSubscription::query()->create(['user_id' => $user->getKey(), 'market_id' => $market->getKey(), 'active' => true]);
}

function marketHoursFund(User $user, int $quantity): void
{
    $reference = (string) Str::uuid7();
    app(CreditLedger::class)->issue($user, $reference, $quantity, ['origin' => 'promotion', 'reference' => $reference], 'Test campaign');
}
