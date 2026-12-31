<?php

use App\Domain\News\CryptoFeeds;
use App\Domain\Operations\ServerOptions;

$option ??= new ServerOptions;

return [
    'authorities' => [...array_keys(CryptoFeeds::STATUS), 'announcements.bybit.com', 'www.icon.foundation', 'bitcoincore.org', 'www.federalreserve.gov', 'www.bls.gov', 'www.bea.gov', 'blog.ethereum.org', 'blog.kraken.com', 'www.binance.com', 'www.coinbase.com', 'www.sec.gov', 'www.bankofcanada.ca', 'bitcoin.org', 'www.bitcoinabc.org', 'ndax.io', 'blog.bitso.com', 'crypto.com'],
    'feeds' => ['https://ndax.io/blog/feed.xml' => 'rss', 'https://bitcoincore.org/en/rss.xml' => 'rss', 'https://www.bankofcanada.ca/content_type/upcoming-events/?feed=ical' => 'ics', 'https://www.bea.gov/news/schedule/ics/online-calendar-subscription.ics' => 'ics', 'https://www.federalreserve.gov/monetarypolicy/fomccalendars.htm' => 'fed', 'https://blog.ethereum.org/en/feed.xml' => 'rss', 'https://blog.kraken.com/rss.xml' => 'rss', 'https://www.bls.gov/schedule/news_release/bls.ics' => 'ics'],
    'discovery' => array_filter(explode(',', (string) $option('SCHEDULED_DISCOVERY_FEEDS', ''))),
    'chains' => array_filter(['ETH' => $option('SCHEDULED_ETH_RPC', 'https://ethereum-rpc.publicnode.com'), 'BTC' => $option('SCHEDULED_BTC_RPC', 'https://bitcoin-rpc.publicnode.com')]),
];
