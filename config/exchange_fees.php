<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Trusted exchange taker-fee ceilings for training/economic evaluation
    |--------------------------------------------------------------------------
    |
    | Trademinator training and candle-period selection use the highest known
    | applicable one-side taker fee. If CCXT reports a lower market/account fee,
    | the configured published ceiling wins so training remains conservative.
    | Keep every ceiling sourced and review it when an exchange changes fees.
    |
    | Rates are decimal fractions: 0.002 = 0.20%, 0.005 = 0.50%.
    |
    */
    // Denomination evidence is independent of the training fee ceilings.
    // XRP/USD remains provisional until controlled execution confirms it.
    'spot_fee_conventions' => [
        'cryptocom' => [
            // The default spot fee is the received asset. M5 explicitly requests
            // that asset. This is documentation, not controlled live evidence.
            'symbols' => ['ETH/USD'],
            'fee_side' => 'get',
            'percentage' => true,
            'evidence_status' => 'documented_examples',
            'reviewed_at' => '2026-12-14',
            'source' => 'https://help.crypto.com/en/articles/9755982-arbitrage-trading-bot',
            'additional_source' => 'https://exchange-docs.crypto.com/exchange/v1/rest-ws/index-insto-8556ea5c-4dbb-44d4-beb0-20a4d31f63a7.html',
        ],
        'bitso' => [
            'symbols' => ['XRP/USD'],
            'fee_side' => 'get',
            'percentage' => true,
            'evidence_status' => 'documented_examples',
            'reviewed_at' => '2026-12-12',
            'source' => 'https://docs.bitso.com/bitso-api/docs/user-trades',
            'additional_source' => 'https://docs.bitso.com/bitso-api/docs/list-user-trades',
        ],
    ],
    // Paper simulations use the same received-asset assumption as Server
    // tournaments. This is not controlled live-execution evidence.
    'paper_spot_fee_conventions' => [
        'bitso' => [
            'symbols' => ['ADA/USD', 'ATOM/USD', 'AVAX/USD', 'BAR/USD', 'BCH/USD',
                'BTC/USD', 'BTC/MXN', 'DOGE/USD', 'ETH/USD', 'SOL/USD', 'SOL/MXN',
                'USDT/MXN', 'USDT/ARS', 'XRP/USD', 'XRP/MXN', 'USD/MXN'],
            'fee_side' => 'get',
            'percentage' => true,
            'evidence_status' => 'simulation_assumption',
            'reviewed_at' => '2026-12-28',
            'source' => 'https://docs.bitso.com/bitso-api/docs/user-trades',
            'additional_source' => 'https://docs.bitso.com/bitso-api/docs/list-user-trades',
        ],
    ],
    'taker_overrides' => [
        'ndax' => [
            'rate' => 0.002,
            // Published flat rate covers both spot maker and taker. The CAD
            // denomination is documented in Ndax's public buy/sell help.
            'spot_maker_ceiling' => '0.002',
            'spot_fee_side' => 'quote',
            'spot_fee_side_quote_currencies' => ['CAD'],
            'reviewed_at' => '2026-12-12',
            'source' => 'https://ndax.io/en/fees',
            'note' => 'NDAX publishes a flat 0.20% fee per buy or sell, with no maker/taker split. CAD buy and sell help confirms the fee is in CAD: https://ndax.io/en/support/trading_and_investing/buy-cryptocurrency and https://ndax.io/en/support/trading_and_investing/sell-cryptocurrency.',
        ],
        'cryptocom' => [
            'rate' => 0.005,
            'reviewed_at' => '2026-10-01',
            'source' => 'https://crypto.com/exchange/document/fees-limits',
            'note' => 'Crypto.com Exchange Level 1 base spot taker fee without CRO balance is 0.50%; account volume/CRO discounts may reduce the actual fee.',
        ],
        'poloniex' => [
            'rate' => 0.002,
            'spot_maker_ceiling' => '0.002',
            'reviewed_at' => '2026-11-05',
            'source' => 'https://www.poloniex.com/fee',
            'note' => 'Poloniex VIP 0 spot maker/taker fee is 0.20%; VIP tiers and TRX/HTX deductions may reduce the actual fee.',
        ],
        'kraken' => [
            'rate' => 0.008,
            'reviewed_at' => '2026-10-02',
            'source' => 'https://www.kraken.com/features/fee-schedule',
            'note' => 'Kraken Pro Tier 1 spot taker fee is 0.80%; higher-volume/AoP tiers reduce the fee, so training uses the 0.80% ceiling.',
        ],
    ],
];
