<?php

namespace App\Domain\News;

use App\Domain\MarketEvents\GdeltForkClassifier;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

final class EventSources
{
    public function __construct(private ScheduledEvents $events, private IntakeHttp $http, private IntakeParser $parser, private GdeltForkClassifier $forks) {}

    public function collect(): array
    {
        $status = [];
        $last = Cache::get('scheduled:article_cursor');
        $articles = DB::table('news_articles')->where('id', '>', $last ?? max(0, (int) DB::table('news_articles')->max('id') - 500))->orderBy('id')->limit(1000)->get(['id', 'url', 'title', 'published_ms']);
        foreach ($articles as $article) {
            if ($this->official($article->url) && $article->published_ms && preg_match('/fork|upgrade|airdrop|halving|unlock|migration|maintenance|listing|rate decision/i', $article->title)) {
                try {
                    $row = $this->parser->parse($this->fetch($article->url), $article->url, 'article')[0][0] ?? [];
                    $row['url'] = $article->url;
                    if ($notice = $this->article($row)) {
                        $this->events->record($notice);
                    }
                } catch (Throwable $e) {
                    $status['discovery_errors'] = ($status['discovery_errors'] ?? 0) + 1;
                }
                $attempted = ($attempted ?? 0) + 1;
            }
            $cursor = $article->id;
            if (($attempted ?? 0) >= 4) {
                break;
            }
        }
        if (isset($cursor)) {
            Cache::put('scheduled:article_cursor', $cursor, 604800);
        }
        foreach (config('scheduled.feeds') + array_fill_keys(config('scheduled.discovery'), 'discovery') as $url => $kind) {
            $key = $kind === 'discovery' ? 'discovery:'.hash('sha256', $url) : $url;
            try {
                if ($url === BlsCalendar::URL) {
                    $status[$url] = app(BlsCalendar::class)->collect($this->fetch(...), $this->calendar(...));

                    continue;
                }
                $body = $this->fetch($url);
                $rows = match ($kind) {
                    'fed' => $this->fed($body, $url),
                    'ics' => $this->calendar($body, $url),
                    'json' => json_decode($body, true, 32, JSON_THROW_ON_ERROR),
                    default => $this->parser->parse($body, $url, 'feed')[0]
                };
                $status[$key] = 0;
                $attempts = 0;
                foreach (array_slice($rows, 0, 300) as $row) {
                    if (in_array($kind, ['rss', 'discovery'], true)) {
                        $link = $row['url'] ?? '';
                        if (! $this->official($link)) {
                            continue;
                        }
                        if ($kind === 'discovery') {
                            if ($attempts++ >= 4) {
                                break;
                            }
                            $row = $this->parser->parse($this->fetch($link), $link, 'article')[0][0] ?? [];
                            $row['url'] = $link;
                        } elseif (parse_url($link, PHP_URL_HOST) !== parse_url($url, PHP_URL_HOST)) {
                            continue;
                        }
                        if ($kind === 'rss' && in_array(parse_url($link, PHP_URL_HOST), ['ndax.io', 'bitcoincore.org'], true)) {
                            if (! preg_match('/\b(?:will (?:list|delist)|delisting|scheduled maintenance|hard fork|network upgrade|token migration|halving|airdrop snapshot)\b/i', $row['title']) || $attempts++ >= 3) {
                                continue;
                            }
                            if (! $row['body']) {
                                try {
                                    $article = $this->parser->parse($this->fetch($link), $link, 'article')[0][0] ?? [];
                                    $row['body'] = $article['body'] ?? '';
                                } catch (Throwable) {
                                    continue;
                                }
                            }
                        }
                        $row = $this->article($row);
                        if (! $row) {
                            continue;
                        }
                    } elseif ($kind === 'json') {
                        $row['url'] = $url;
                    }
                    try {
                        if (in_array($kind, ['ics', 'fed'], true)) {
                            $row['calendar'] = true;
                        }
                        $this->events->record($row);
                        $status[$key]++;
                    } catch (\InvalidArgumentException|ValidationException $e) {
                        $status['rejected'] = ($status['rejected'] ?? 0) + 1;
                    }
                }
            } catch (Throwable $e) {
                $status[$key] = $kind === 'discovery' ? 'unavailable' : $e->getMessage();
            }
        }

        return $status + app(CryptoFeeds::class)->collect($this->fetch(...), $this->article(...));
    }

    public function official(string $url): bool
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (isset(CryptoFeeds::STATUS[$host]) || in_array($host, ['announcements.bybit.com', 'www.icon.foundation'], true)) {
            return false;
        }

        return str_starts_with($url, 'https://') && in_array(parse_url($url, PHP_URL_HOST), config('scheduled.authorities'), true);
    }

    public function fetch(string $url): string
    {
        try {
            $response = $this->http->get($url);
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 425) {
                throw $e;
            }
            sleep(5);
            $response = $this->http->get($url);
        }
        if ($response['status'] !== 200 || $response['url'] !== $url) {
            throw new RuntimeException('Unverified response '.$response['status']);
        }

        return $response['body'];
    }

    public function fed(string $html, string $url, bool $past = false): array
    {
        $rows = [];
        preg_match_all('~(\d{4}) FOMC Meetings|fomc-meeting__month[^>]*>\s*<strong>([^<]+)</strong>.*?fomc-meeting__date[^>]*>([\d\-* ]+)<~s', $html, $matches, PREG_SET_ORDER);
        foreach ($matches as $m) {
            if ($m[1]) {
                $year = (int) $m[1];
                $index = 0;

                continue;
            }
            if (! isset($year)) {
                continue;
            }
            $index++;
            $month = last(explode('/', trim($m[2])));
            $day = (int) last(explode('-', trim($m[3])));
            $at = strtotime("$day $month $year UTC");
            if (! $at || (($at < now()->timestamp) !== $past)) {
                continue;
            }
            $rows[] = ['id' => "fomc-$year-$index", 'category' => 'rates', 'title' => 'Federal Reserve · FOMC meeting ends', 'url' => $url, 'date' => gmdate('Y-m-d', $at)];
        }

        return $rows;
    }

    public function calendar(string $body, string $url, bool $past = false): array
    {
        $rows = [];
        foreach (array_slice(explode('BEGIN:VEVENT', preg_replace('/\r?\n[ \t]/', '', $body)), 1) as $text) {
            if (! preg_match('/^UID:(.+)/m', $text, $id) || ! preg_match('/^SUMMARY:(.+)/m', $text, $title) || ! preg_match('/^DTSTART(?:;VALUE=DATE-TIME)?(?:;TZID=([A-Za-z_\/]+))?:(\d{8}T\d{6})(Z?)/m', $text, $date)) {
                continue;
            }
            if (! $date[3] && ! $date[1]) {
                continue;
            }
            $at = new \DateTimeImmutable($date[2], new \DateTimeZone($date[3] ? 'UTC' : $date[1]));
            if (($at->getTimestamp() < now()->timestamp) !== $past) {
                continue;
            }
            $name = str_replace('\,', ',', trim($title[1]));
            $bank = parse_url($url, PHP_URL_HOST) === 'www.bankofcanada.ca';
            $rates = $bank && stripos($name, 'interest rate announcement') !== false;
            if ($bank && ! $rates && ! preg_match('/Business Outlook Survey|Consumer Expectations/i', $name)) {
                continue;
            }
            $rows[] = ['id' => trim($id[1]), 'category' => $rates ? 'rates' : 'economic', 'title' => ($bank ? 'Bank of Canada · ' : '').$name, 'url' => $url, 'date' => $at->format('c'), 'cancelled' => str_contains($text, 'STATUS:CANCELLED')];
        }

        return $rows;
    }

    public function article(array $row, bool $historical = false): ?array
    {
        if (! $this->official($row['url'] ?? '')) {
            return null;
        }
        $title = trim($row['title'] ?? '');
        $text = $title.' '.mb_substr(strip_tags($row['body'] ?? ''), 0, 4000);
        [$ms] = $this->parser->date(($row['modified'] ?? null) ?: ($row['date'] ?? ''));
        if (! $ms || $ms > now()->getTimestampMs()) {
            return null;
        }
        $symbols = Cache::remember('scheduled:assets', 3600, fn (): array => DB::table('markets as m')->join('market_subscriptions as s', 's.market_id', '=', 'm.market_id')->where('s.active', true)->distinct()->pluck('m.symbol')->flatMap(fn (string $s): array => explode('/', $s))->unique()->values()->all());
        $fork = $this->forks->classify($title, [[$text]], $symbols);
        $kind = match ($fork['event_type']) {
            'token_migration' => 'migration','chain_split','protocol_hard_fork','snapshot_airdrop' => $fork['event_type'],default => null
        };
        foreach (['delisting' => 'delist(?:ing|s)?', 'listing' => 'listing|will list', 'halving' => 'halving', 'unlock' => 'token unlock', 'burn' => 'token burn', 'staking' => 'staking reward distribution', 'maintenance' => 'scheduled maintenance', 'migration' => 'token migration', 'regulation' => 'regulatory decision', 'rates' => 'interest rate decision', 'economic' => 'consumer price index', 'protocol_hard_fork' => 'hard fork|mainnet upgrade', 'snapshot_airdrop' => 'airdrop snapshot'] as $type => $pattern) {
            if (! $kind && preg_match('/\b('.$pattern.')\b/i', $title)) {
                $kind = $type;
            }
        }
        if (! $kind || preg_match('/\b(testnet|rumou?r|might|could|unconfirmed|no hard fork)\b/i', $title)) {
            return null;
        }
        if (preg_match('/mainnet.{0,60}(?:not yet|TBD|undecided)/i', $text)) {
            return null;
        }
        $date = null;
        if (preg_match('/\b(?:rescheduled for|postponed until|moved to|delayed until)\s+(\d{4}-\d\d-\d\d(?:T\d\d:\d\d(?::\d\d)?Z)?)/i', $text, $revision)) {
            $date = $revision[1];
        } elseif (preg_match('/\b(?:at|for|on|until|to|scheduled[: ]+)\s*(\d{4}-\d\d-\d\d(?:T\d\d:\d\d(?::\d\d)?Z)?|Q[1-4] \d{4}|[A-Z][a-z]{2,8} (?:\d{1,2},? )?\d{4})\b/i', $text, $m)) {
            $raw = $m[1];
            if (preg_match('/^Q([1-4]) (\d{4})$/i', $raw, $q)) {
                $date = $q[2].'-Q'.$q[1];
            } elseif (is_numeric($raw[0])) {
                $date = $raw;
            } elseif ($ts = strtotime($raw.' UTC')) {
                $date = gmdate(preg_match('/ \d{1,2},? /', $raw) ? 'Y-m-d' : 'Y-m', $ts);
            }
        }
        preg_match('/\b(?:block height|activation block|snapshot block|block number)\s*[:#]?\s*([\d,]+)/i', $text, $height);
        $host = parse_url($row['url'], PHP_URL_HOST);
        if (preg_match('/\b(\d{4}-\d\d-\d\d)[ T](\d\d:\d\d(?::\d\d)?)\s*(?:UTC|Z)\b/i', $text, $instant) && $date === $instant[1]) {
            $date = $instant[1].'T'.$instant[2].'Z';
        }
        $assets = $fork['matched_symbols'];
        if ($host === 'blog.ethereum.org') {
            array_unshift($assets, 'ETH');
        }
        if ($host === 'bitcoincore.org' || preg_match('/\bBitcoin\b/i', $title) && ! preg_match('/\bBitcoin Cash\b/i', $title)) {
            array_unshift($assets, 'BTC');
        }
        $bitcoin = $host === 'bitcoincore.org' || preg_match('/\b(Bitcoin|BTC)\b/i', $title) && ! preg_match('/\b(Bitcoin (Cash|Gold|SV)|BCH|BSV)\b/i', $title);
        $ethereum = $host === 'blog.ethereum.org' || preg_match('/\b(Ethereum|ETH)\b/i', $title);
        $chain = $bitcoin === (bool) $ethereum || preg_match('/\b(layer 2|L2|rollup|sidechain|arbitrum|optimism|polygon|base network|ethereum classic|ETC)\b/i', $title) ? null : ($bitcoin ? 'BTC' : 'ETH');
        if ($host === 'ndax.io' && ! $date && empty($height[1]) && ! preg_match('/cancelled|postponed|delayed/i', $title)) {
            return null;
        }
        $cancelled = (bool) preg_match('/\bcancell?ed\b/i', $title);
        $postponed = (bool) preg_match('/\b(postponed|delayed|rescheduled)\b/i', $title);
        if ($postponed && ! preg_match('/\b(?:until|to|rescheduled for)\b/i', $text)) {
            $date = null;
        }
        if (! $historical && $ms < now()->subDays(30)->getTimestampMs() && (! $date || ScheduledEvents::range($date)[1] < now()->timestamp)) {
            return null;
        }
        $id = $row['url'];
        if (preg_match('/\b(?:ethereum\s+)?([a-z]{4,24})\s+(?:mainnet\s+)?(?:hard fork|network upgrade|mainnet upgrade)\b/i', $title, $name) && ! in_array(strtolower($name[1]), ['ethereum', 'bitcoin', 'scheduled', 'upcoming', 'support', 'mainnet', 'next', 'planned', 'another', 'will', 'with', 'that', 'this', 'the'], true)) {
            $group = $kind.'|'.strtolower($name[1]).'|'.($assets[0] ?? '');
            $id = $group;
        }

        return ['id' => $id, 'group' => $group ?? null, 'title' => $title, 'category' => $kind, 'date' => $date, 'chain' => isset($height[1]) ? $chain : null, 'height' => isset($height[1]) ? (int) str_replace(',', '', $height[1]) : null, 'assets' => array_values(array_unique($assets)), 'support' => preg_match('/\bwill support\b/i', $title) ? true : (preg_match('/\bwill not support\b/i', $title) ? false : null), 'exchange' => match ($host) {
            'blog.kraken.com' => 'kraken','www.binance.com' => 'binance','ndax.io' => 'ndax',default => null
        }, 'published' => intdiv($ms, 1000), 'cancelled' => $cancelled, 'postponed' => $postponed, 'url' => $row['url']];
    }

    public function blocks(): array
    {
        return app(BlockTracker::class)->refresh();
    }
}
