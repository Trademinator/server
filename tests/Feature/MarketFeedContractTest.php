<?php

use App\Domain\Commercial\CommercialEntitlements;
use App\Domain\MarketData\MarketSubscriptionEntitlement;

it('has a separate billing entitlement seam for market subscriptions', function () {
    expect(app(MarketSubscriptionEntitlement::class))->toBeInstanceOf(CommercialEntitlements::class);
});
