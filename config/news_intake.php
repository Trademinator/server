<?php

return [
    'directories' => [
        'https://raw.githubusercontent.com/mclassy/Cryptocurrency-RSS-Feed-List/master/README.md',
        'https://rss.feedspot.com/canadian_cryptocurrency_rss_feeds/',
    ],
    // Discovered publications require review before they may supply training labels.
    'seeds' => [
        'https://blog.shakepay.com/rss/',
        'https://blog.kraken.com/feed/',
        'https://cointelegraph.com/feed',
        'https://www.newton.co/blog',
        'https://ndax.io/en/blog',
        'https://bitbuy.ca/crypto-news',
        'https://blog.netcoins.com/',
    ],
    'batch' => 30,
];
