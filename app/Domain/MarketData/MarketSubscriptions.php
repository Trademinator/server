<?php

namespace App\Domain\MarketData;

use App\Domain\Commercial\CommercialAccounts;
use App\Domain\Commercial\MarketSlots;
use App\Domain\Operations\ActionLog;
use App\Models\Exchange;
use App\Models\Market;
use App\Models\MarketSubscription;
use App\Models\User;
use App\Repositories\ExchangeRepository;
use InvalidArgumentException;

final class MarketSubscriptions
{
    public function __construct(private readonly MarketSubscriptionEntitlement $entitlement, private readonly ExchangeRepository $exchanges, private readonly MarketCatalog $catalog, private readonly ExchangeMetadata $metadata, private readonly CommercialAccounts $accounts, private readonly MarketSlots $slots) {}

    public function subscribe(User $user, Exchange $exchange, string $symbol, string $tickSize, bool $spotOnly = false, ?string $replaceMarketId = null): MarketSubscription
    {
        if ($user->suspended_at !== null) {
            throw new InvalidArgumentException('The account is suspended.');
        }
        if ($symbol === '' || mb_strlen($symbol) > 32 || ! preg_match('/^\d{1,12}(?:\.\d{1,18})?$/D', $tickSize)
            || (float) $tickSize <= 0) {
            throw new InvalidArgumentException('Provide a valid exchange symbol and positive decimal tick size (up to 18 fractional digits).');
        }
        if ($replaceMarketId === null && ! $this->entitlement->canSubscribe($user, $exchange, $symbol)) {
            throw new InvalidArgumentException('Check available slots and market readiness under Subscription, or choose a market to replace.');
        }
        if ($spotOnly) {
            // Reuse the bounded, server-side catalogue used by the form. Do not
            // reload all currencies and derivatives on the subsequent POST.
            $options = $this->catalog->forExchange($exchange, $user);
            if ($options['periods'] === [] || ! in_array($symbol, array_column($options['symbols'], 'value'), true)) {
                throw new InvalidArgumentException('This exchange does not list the requested spot symbol with a supported candle period.');
            }
        } else {
            $this->metadata->assertUsable($exchange, spotOnly: false, user: $user);
            $this->exchanges->setExchange($exchange, user: $user);
            if (! array_intersect(array_keys($this->exchanges->periods()), CandleTimeframe::SUPPORTED)) {
                throw new InvalidArgumentException('This exchange does not offer a supported OHLCV candle period.');
            }
            if (! array_key_exists($symbol, $this->exchanges->markets())) {
                throw new InvalidArgumentException('This exchange does not list the requested symbol.');
            }
        }

        $subscription = $this->accounts->locked($user, function (object $account) use ($user, $exchange, $symbol, $tickSize, $replaceMarketId): MarketSubscription {
            $market = Market::query()->lockForUpdate()->firstOrCreate(
                ['exchange_id' => $exchange->exchange_id, 'symbol' => $symbol], ['tick_size' => $tickSize]);
            if (bccomp((string) $market->tick_size, $tickSize, 18) !== 0) {
                throw new InvalidArgumentException('This market already has a different tick size.');
            }

            return $this->slots->assign($user, $account, $market, $replaceMarketId);
        });

        app(ActionLog::class)->write($subscription->active ? 'subscription.activated' : 'subscription.reserved', ['subject_id' => $user->user_id,
            'subscription_id' => $subscription->market_subscription_id, 'market_id' => $subscription->market_id, 'outcome' => 'completed']);

        return $subscription;
    }

    public function unsubscribe(User $user, Market $market): void
    {
        $this->slots->unsubscribe($user, $market->market_id);
        app(ActionLog::class)->write('subscription.deactivated', ['subject_id' => $user->user_id,
            'market_id' => $market->market_id, 'outcome' => 'completed']);
    }
}
