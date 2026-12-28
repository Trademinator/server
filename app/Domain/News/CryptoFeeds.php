<?php

namespace App\Domain\News;

use RuntimeException;
use Throwable;

final class CryptoFeeds
{
    public const STATUS = [
        'status.bitso.com' => 'bitso',
        'status.crypto.com' => 'cryptocom',
        'status.kraken.com' => 'kraken',
        'status.coinbase.com' => 'coinbase',
        'status.exchange.coinbase.com' => 'coinbase',
        'status.solana.com' => 'solana',
    ];

    public const BINANCE = 'https://www.binance.com/bapi/composite/v1/public/cms/article/list/query?type=1&pageNo=1&pageSize=10';

    public const BYBIT = 'https://api.bybit.com/v5/announcements/index?locale=en-US&limit=20';

    public const DESK = 'https://chainreport.co/wp-json/chr-desk/v1/data/';

    private const CALENDARS = ['upgrades' => 'fork-desk', 'delistings' => 'delisting-radar', 'sunset-deadlines' => 'sunset-desk'];

    public function __construct(private ScheduledEvents $events, private IntakeParser $parser) {}

    /** Discovery feeds supply links only. Only purpose-specific official paths may enter the verifier. */
    public function collect(callable $fetch, callable $classify): array
    {
        $report = [];
        $accepted = [];
        $candidates = [];
        $binance = [];
        $save = function (array $notice) use (&$accepted): void {
            if (isset($accepted[$notice['url']])) {
                return;
            }
            if (($notice['published'] ?? 0) > now()->timestamp) {
                return;
            }
            if (! empty($notice['date']) && ScheduledEvents::range($notice['date'])[1] < now()->timestamp && ! ($notice['cancelled'] ?? false)) {
                return;
            }
            $this->events->record($notice);
            $accepted[$notice['url']] = true;
        };
        foreach (self::STATUS as $host => $exchange) {
            $url = 'https://'.$host.'/history.atom';
            try {
                $rows = $this->parser->parse($fetch($url), $url, 'feed')[0];
                if (! $rows) {
                    throw new RuntimeException('Missing status entries');
                }
                $before = count($accepted);
                foreach (array_slice($rows, 0, 100) as $row) {
                    if ($notice = $this->statusNotice($host, $row)) {
                        $save($notice);
                    }
                }
                $report[$url] = count($accepted) - $before;
            } catch (Throwable) {
                $report[$url] = 'unavailable';
            }
        }

        try {
            $rows = json_decode($fetch(self::BYBIT), true, 32, JSON_THROW_ON_ERROR);
            if (($rows['retCode'] ?? null) !== 0 || ! is_array($rows['result']['list'] ?? null)) {
                throw new RuntimeException('Invalid Bybit list');
            }
            $before = count($accepted);
            foreach ($rows['result']['list'] as $row) {
                if ($notice = $this->bybit($row)) {
                    $save($notice);
                }
            }
            $report[self::BYBIT] = count($accepted) - $before;
        } catch (Throwable) {
            $report[self::BYBIT] = 'unavailable';
        }

        try {
            $catalogs = json_decode($fetch(self::BINANCE), true, 32, JSON_THROW_ON_ERROR)['data']['catalogs'] ?? [];
            if (! $catalogs) {
                throw new RuntimeException('No Binance catalogs');
            }
            foreach ($catalogs as $catalog) {
                if (! in_array($catalog['catalogId'], [48, 161, 157, 128], true)) {
                    continue;
                }
                foreach ($catalog['articles'] as $item) {
                    $title = $item['title'];
                    if (! $this->category($title) || ! preg_match('/^[a-f0-9]{32}$/D', $item['code'])) {
                        continue;
                    }
                    if (preg_match('/\b(\d{4}-\d\d-\d\d)\b/', $title, $date) && $date[1] < gmdate('Y-m-d', now()->timestamp)) {
                        continue;
                    }
                    $binance[$item['code']] = $item['releaseDate'];
                }
            }
            arsort($binance);
            $report[self::BINANCE] = ['candidates' => count($binance)];
        } catch (Throwable) {
            $report[self::BINANCE] = 'unavailable';
        }

        foreach (self::CALENDARS as $dataset => $page) {
            $url = self::DESK.$dataset.'.json';
            try {
                $payload = json_decode($fetch($url), true, 32, JSON_THROW_ON_ERROR);
                if (($payload['dataset'] ?? null) !== $dataset || ! is_array($payload['rows'] ?? null)) {
                    throw new RuntimeException('Invalid discovery dataset');
                }
                foreach (array_slice($payload['rows'], 0, 500) as $item) {
                    if (! in_array($item['phase'] ?? $item['status'] ?? '', ['scheduled', 'upcoming', 'delayed'], true)) {
                        continue;
                    }
                    $link = $item['source_url'] ?? $item['official_url'] ?? null;
                    if (is_string($link) && strlen($link) < 1500) {
                        $candidates[$dataset][$link] = true;
                    }
                }
                $report[$url] = ['credit' => 'ChainReport Network Desk · CC BY 4.0 · https://chainreport.co/'.$page.'/', 'links' => count($candidates[$dataset] ?? [])];
            } catch (Throwable) {
                $report[$url] = 'unavailable';
            }
        }

        $pages = [];
        foreach ($candidates as $links) {
            foreach (array_keys($links) as $link) {
                if (preg_match('~^https://www\.binance\.com/en/support/announcement/detail/([a-f0-9]{32})$~D', $link, $code)) {
                    $binance[$code[1]] ??= 0;
                } elseif (preg_match('~^https://(?:www\.icon\.foundation/blog/\d{4}|blog\.ethereum\.org/(?:en/)?\d{4}/\d{2}/\d{2})/[a-zA-Z0-9_-]+/?$~D', $link)) {
                    $pages[$link] = true;
                }
            }
        }
        $failed = 0;
        foreach (array_slice(array_keys($pages), 0, 4) as $link) {
            try {
                $row = $this->parser->parse($fetch($link), $link, 'article')[0][0] ?? [];
                if (! $row || preg_match('/testnet|mainnet.{0,60}(?:not yet|TBD|undecided)/i', $row['title'].' '.$row['body'])) {
                    continue;
                }
                $row['url'] = $link;
                $notice = str_starts_with($link, 'https://www.icon.foundation/') ? $this->icon($row) : $classify($row);
                if ($notice && (! empty($notice['date']) || ! empty($notice['height']) || ($notice['cancelled'] ?? false))) {
                    $save($notice);
                }
            } catch (Throwable) {
                $failed++;
            }
        }
        foreach (array_slice(array_keys($binance), 0, 6) as $code) {
            try {
                $data = json_decode($fetch('https://www.binance.com/bapi/composite/v1/public/cms/article/detail/query?articleCode='.$code), true, 64, JSON_THROW_ON_ERROR);
                if (($data['data']['code'] ?? null) !== $code) {
                    throw new RuntimeException('Article mismatch');
                }
                if ($notice = $this->binance($data['data'])) {
                    $save($notice);
                }
            } catch (Throwable) {
                $failed++;
            }
        }
        foreach ($candidates as $dataset => $links) {
            $report[self::DESK.$dataset.'.json']['confirmed'] = count(array_intersect_key($links, $accepted));
        }
        $report['crypto_verification'] = ['accepted' => count($accepted), 'errors' => $failed];

        return $report;
    }

    private function statusNotice(string $host, array $row): ?array
    {
        $url = $row['url'];
        if (! preg_match('~^https://'.preg_quote($host, '~').'/incidents/[a-z0-9]+$~D', $url)) {
            return null;
        }
        $body = trim($row['body']);
        $cancelled = (bool) preg_match('/^(?:.{0,180}\s)?cancell?ed\s*[-:]/i', $body);
        if (! $cancelled && ! str_starts_with($body, 'THIS IS A SCHEDULED EVENT')) {
            return null;
        }
        [$at] = IntakeParser::date($row['date']);
        [$known] = IntakeParser::date($row['modified']);
        if (! $at || ! $known || (! $cancelled && $at <= now()->getTimestampMs())) {
            return null;
        }
        $title = $row['title'];
        $type = preg_match('/migration/i', $title) ? 'migration' : 'maintenance';
        $assets = $host === 'status.solana.com' ? ['SOL'] : $this->symbols($title);

        return ['id' => $url, 'url' => $url, 'title' => $title, 'category' => $type, 'date' => gmdate('c', intdiv($at, 1000)), 'published' => intdiv($known, 1000), 'assets' => $assets, 'exchange' => $host === 'status.solana.com' ? null : self::STATUS[$host], 'cancelled' => $cancelled];
    }

    private function bybit(array $item): ?array
    {
        $url = $item['url'] ?? '';
        if (! preg_match('~^https://announcements\.bybit\.com/en-US/article/[-a-z0-9]+/$~iD', $url) || ! is_int($item['publishTime'] ?? null)) {
            return null;
        }
        if (! preg_match('/^Bybit to Delist (?:\d+ (?:Token|Trading Pair)\(s\)|[A-Z0-9 ,]+) on ([A-Z][a-z]{2,8} \d{1,2}, \d{4})$/D', $item['title'], $m)) {
            return null;
        }
        $at = strtotime($m[1].' UTC');
        if (! $at) {
            return null;
        }

        return ['id' => $url, 'url' => $url, 'title' => $item['title'], 'category' => 'delisting', 'date' => gmdate('Y-m-d', $at), 'published' => intdiv($item['publishTime'], 1000), 'assets' => $this->symbols($item['title']), 'exchange' => 'bybit'];
    }

    private function icon(array $row): ?array
    {
        if (! preg_match('/migration/i', $row['title']) || ! preg_match('/final ([A-Z0-9]+) → ([A-Z0-9]+) migration deadline is ([A-Z][a-z]+ \d+, \d{4})/u', $row['body'], $m)) {
            return null;
        }
        $at = strtotime($m[3].' UTC');
        if (! $at) {
            return null;
        }

        return ['id' => $row['url'], 'url' => $row['url'], 'title' => $row['title'], 'category' => 'migration', 'date' => gmdate('Y-m-d', $at), 'assets' => [$m[1], $m[2]]];
    }

    private function symbols(string $text): array
    {
        preg_match_all('/\b[A-Z][A-Z0-9]{1,11}\b/', $text, $matches);

        return array_values(array_diff(array_unique($matches[0]), ['UTC', 'API', 'ETF', 'NFT', 'USA', 'USD', 'EVM', 'ERC20', 'BEP20', 'TRC20', 'SPEI', 'CEP', 'DRP', 'THIS', 'IS', 'SCHEDULED', 'EVENT']));
    }

    private function category(string $title): ?string
    {
        if (preg_match('/\b(futures|margin|tradfi|alpha|perpetual|stocks?|bstocks|options|wallet will|testnet)\b/i', $title)) {
            return null;
        }

        return match (true) {
            (bool) preg_match('/will delist|removal of spot trading pairs/i', $title) => 'delisting',
            (bool) preg_match('/will list\b/i', $title) => 'listing',
            (bool) preg_match('/network upgrade|hard fork/i', $title) => 'protocol_hard_fork',
            (bool) preg_match('/token (swap|migration)/i', $title) => 'migration',
            (bool) preg_match('/wallet maintenance/i', $title) => 'maintenance',
            (bool) preg_match('/discontinue support for the .+ network/i', $title) => 'network_support_end',
            default => null,
        };
    }

    public function binance(array $item): ?array
    {
        $type = $this->category($item['title']);
        if (! $type || ! is_int($item['publishDate'] ?? null)) {
            return null;
        }
        $tree = json_decode($item['body'], true, 64, JSON_THROW_ON_ERROR);
        $text = '';
        array_walk_recursive($tree, static function (mixed $value, string $key) use (&$text): void {
            if ($key === 'text' && is_string($value)) {
                $text .= $value;
            }
        });
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5);
        if (! preg_match_all('/(\d{4}-\d\d-\d\d) (\d\d:\d\d)(?::\d\d)?\s*\(UTC\)/', $text, $times, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $matches = [];
        foreach ($times as $time) {
            $offset = $time[0][1];
            $around = substr($text, max(0, $offset - 90), min(90, $offset) + 165);
            $pattern = match ($type) {
                'listing' => 'open trading|trading will (start|open)',
                'delisting' => 'cease trading|delist|stop trading',
                'network_support_end' => 'withdrawals.{0,90}(suspended|cease|discontinued)',
                'protocol_hard_fork' => 'hard fork|network upgrade',
                'migration' => 'token swap|migration',
                default => 'maintenance',
            };
            if (preg_match('/'.$pattern.'/i', $around)) {
                $matches[$time[1][0].'T'.$time[2][0].':00Z'] = $around;
            }
        }
        if (count($matches) !== 1) {
            return null;
        }
        $url = 'https://www.binance.com/en/support/announcement/detail/'.$item['code'];
        $assets = $this->symbols($item['title']);
        if ($type === 'network_support_end') {
            $assets = $this->symbols(current($matches));
        }

        return ['id' => $url, 'url' => $url, 'title' => $item['title'], 'category' => $type, 'date' => array_key_first($matches), 'assets' => $assets, 'exchange' => 'binance', 'published' => intdiv($item['publishDate'], 1000)];
    }
}
