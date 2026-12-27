<?php

namespace App\Domain\News;

use App\Domain\MarketEvents\GdeltClient;
use App\Jobs\NewsIntakeWork;
use ccxt\Exchange;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;

final class IntakeCollect
{
    public function __construct(private Intake $intake, private IntakeHttp $http, private IntakeParser $parser) {}

    /** Reuse an existing CCXT response without persisting raw exchange payloads. */
    public static function rememberWebsites(?string $exchange, ?array $currencies): void
    {
        if (! $exchange || ! $currencies || config('news.mode', 'off') === 'off') {
            return;
        }
        try {
            $sites = [];
            foreach ($currencies as $symbol => $currency) {
                if (! is_array($currency)) {
                    continue;
                }
                if ($url = self::website($currency)) {
                    $sites[$symbol] = $url;
                }
            }
            if ($sites) {
                Cache::put('news:currency-sites:'.$exchange, $sites, 14 * 86400);
            }
        } catch (\Throwable) {
            // An optional cache write must never interrupt normal market discovery.
        }
    }

    private static function website(array $currency): ?string
    {
        $url = $currency['info']['meta']['website'] ?? $currency['info']['website'] ?? $currency['info']['officialWebsite'] ?? null;
        if (! is_string($url)) {
            return null;
        }
        try {
            $url = IntakeHttp::url($url);

            return explode('?', $url, 2)[0];
        } catch (\Throwable) {
            return null;
        }
    }

    public function discover(): void
    {
        foreach (config('news_intake.directories') as $url) {
            $this->intake->register($url, 'directory', false, 'directory');
        }
        foreach (config('news_intake.seeds') as $url) {
            $this->intake->register($url, 'publication', false, str_contains($url, '/feed') || str_contains($url, '/rss') ? 'feed' : 'root');
        }
        if (config('gdelt.enabled')) {
            $this->intake->register('https://data.gdeltproject.org/gdeltv2/lastupdate.txt', 'gdelt', false, 'gdelt');
        }
        $symbols = DB::table('coin_gecko_market_mappings')->whereNotNull('coin_id')->get(['coin_id', 'base_symbol'])->groupBy('base_symbol');
        foreach (DB::table('exchanges')->select('class')->distinct()->cursor() as $exchange) {
            $name = $exchange->class;
            if (! preg_match('/^[a-z0-9_]+$/D', $name)) {
                continue;
            }
            $class = 'ccxt\\'.$name;
            if (! is_subclass_of($class, Exchange::class)) {
                continue;
            }
            $ccxt = new $class;
            foreach ((array) ($ccxt->urls['www'] ?? []) as $url) {
                if (is_string($url)) {
                    $this->safe($url, 'exchange', 'root', ['exchange' => $name]);
                }
            }
            self::rememberWebsites($name, $ccxt->currencies ?? []);
            foreach (Cache::get('news:currency-sites:'.$name, []) as $symbol => $url) {
                $assets = isset($symbols[$symbol]) ? $symbols[$symbol]->pluck('coin_id')->unique()->values()->all() : [];
                $this->safe($url, 'project', 'root', ['assets' => count($assets) === 1 ? $assets : [], 'origin' => 'ccxt']);
            }
        }
        foreach (DB::table('coin_gecko_market_mappings')->whereNotNull('coin_id')->distinct()->pluck('coin_id') as $id) {
            if (! preg_match('/^[a-z0-9._-]+$/iD', $id)) {
                continue;
            }
            $this->intake->register('https://api.coingecko.com/api/v3/coins/'.$id.'?localization=false&community_data=false&developer_data=false&market_data=false', 'project', false, 'coin', ['assets' => [$id]]);
        }
    }

    private function safe(string $url, string $family, string $kind, array $state): void
    {
        try {
            $this->intake->register($url, $family, false, $kind, $state);
        } catch (RuntimeException|\InvalidArgumentException $error) {
            if ($error instanceof QueryException) {
                throw $error;
            }
        }
    }

    public function dispatch(string $mode): int
    {
        if (config('news.mode', 'off') === 'off') {
            return 0;
        }
        $n = 0;
        $now = now()->getTimestampMs();
        $busy = config('platform.distributed') && Queue::size(config('history_backfill.queue', 'history')) > max(120, 4 * config('news.batch'));
        $pause = DB::table('news_intake_state')->where('key', 'paused')->value('value') === '1';
        foreach ([false, true] as $history) {
            if (($history && ($pause || $busy)) || (! $history && $mode === 'history')) {
                continue;
            }
            $due = DB::table('news_endpoints')->where('enabled', true)->where('history', $history)->where('next_ms', '<=', $now);
            if (! $history) {
                $due->where('live', true);
            }
            $hosts = [];
            $limit = $busy ? 2 : ($history ? 10 : config('news_intake.batch', 30));
            $sent = 0;
            foreach ($due->orderByRaw("case kind when 'gdelt' then 0 when 'article' then 1 when 'feed' then 2 else 3 end")->orderBy('next_ms')->orderBy('id')->limit(20 * $limit)->get(['id', 'url']) as $row) {
                $host = parse_url($row->url, PHP_URL_HOST);
                if (isset($hosts[$host])) {
                    continue;
                }
                $hosts[$host] = true;
                $id = $row->id;
                if (! DB::table('news_endpoints')->where('id', $id)->where('next_ms', '<=', $now)->update(['next_ms' => $now + 180000])) {
                    continue;
                }
                NewsIntakeWork::dispatch($id)->onQueue(config('history_backfill.queue', 'history'));
                $n++;
                if (++$sent >= $limit) {
                    break;
                }
            }
        }

        return $n;
    }

    public function run(int $id): void
    {
        $q = DB::table('news_endpoints')->where('id', $id);
        $e = $q->first();
        if (! $e?->enabled || config('news.mode', 'off') === 'off') {
            return;
        }
        $state = json_decode($e->state, true, flags: JSON_THROW_ON_ERROR);
        $now = now()->getTimestampMs();
        try {
            if ($e->kind === 'gdelt') {
                $this->gdelt($e, $state);
                $count = 0;
            } elseif ($e->kind === 'coin') {
                if (! str_starts_with($e->url, 'https://api.coingecko.com/api/v3/coins/')) {
                    throw new RuntimeException('Unexpected metadata URL');
                }
                if (! Cache::add('news:domain:api.coingecko.com', 1, 4)) {
                    throw new RuntimeException('Busy host', 425);
                }
                $r = Http::connectTimeout(4)->timeout(12)->withoutRedirecting()->get($e->url)->throw();
                if (! $r->ok() || ! is_array($r->json('links.homepage'))) {
                    throw new RuntimeException('No official project links');
                }
                foreach ((array) $r->json('links.homepage') as $url) {
                    if (is_string($url) && $url !== '') {
                        $this->safe($url, 'project', 'root', ['assets' => $state['assets'], 'origin' => 'coingecko']);
                    }
                }
                $count = 0;
            } else {
                $r = $this->http->get($e->url, $state + ['limit' => $e->kind === 'article' ? 5242880 : 10485760]);
                if (! in_array($r['status'], [200, 304])) {
                    throw new RuntimeException('HTTP '.$r['status'], $r['status']);
                }
                $state['status'] = $r['status'];
                $count = 0;
                if ($r['status'] === 200) {
                    if ($e->trusted && parse_url($r['url'], PHP_URL_HOST) !== parse_url($e->url, PHP_URL_HOST)) {
                        throw new RuntimeException('Publisher changed');
                    }
                    $count = $this->consume($e, $r['url'], $r['body'], $state);
                    foreach (['etag', 'last-modified'] as $name) {
                        $state[$name] = $r['response'][$name] ?? null;
                    }
                }
            }
            $period = match ($e->kind) {
                'directory','root','coin' => 604800,
                'gdelt' => 900,
                'article','archive' => 86400,
                default => match ($e->family) {
                    'exchange' => 300,'project' => 1800,'negative' => 86400,default => 900
                }
            };
            $interval = $state['interval'] ?? $period;
            if (in_array($e->kind, ['feed', 'listing']) && $e->family !== 'negative') {
                $interval = $count ? max($e->family === 'exchange' ? 60 : 300, (int) ($interval / 2)) : min($e->family === 'exchange' ? 300 : 86400, $interval + 300);
            }
            $state['interval'] = $interval;
            $once = in_array($e->kind, ['article', 'archive']);
            if (! empty($state['offset']) || ! empty($state['row_offset'])) {
                $once = false;
                $interval = 60;
                unset($state['etag'],$state['last-modified']);
            }
            $q->update(['status' => 'operational', 'failures' => 0, 'enabled' => ! $once, 'next_ms' => $now + $interval * 1000, 'updated_at' => now(),
                'latest_ms' => $state['latest'] ?? null, 'oldest_ms' => $state['oldest'] ?? null, 'state' => json_encode($state, JSON_THROW_ON_ERROR)]);
        } catch (\Throwable $ex) {
            $code = $ex->getCode();
            if ($code === 425) {
                $q->update(['next_ms' => $now + 10000]);

                return;
            }
            $period = [900, 3600, 21600, 86400, 259200, 604800][min($e->failures, 5)];
            $status = match ($code) {
                401,403 => 'restricted',410 => 'retired',404 => 'unreachable',default => $e->failures > 3 ? 'unreachable' : 'degraded'
            };
            $state['error'] = get_class($ex).' '.$code;
            if ($e->failures > 1 && isset($state['parent'])) {
                DB::table('news_endpoints')->where('id', $state['parent'])->where('enabled', true)->update(['next_ms' => $now]);
            }
            $q->update(['status' => $status, 'failures' => DB::raw('failures+1'), 'next_ms' => $now + $period * 1000, 'updated_at' => now(), 'state' => json_encode($state)]);
        }
    }

    public function consume(object $e, string $url, string $body, array &$state): int
    {
        $count = 0;
        $root = parse_url($url, PHP_URL_HOST);
        if ($e->kind === 'directory' && $root === 'raw.githubusercontent.com') {
            preg_match_all('~https?://[^\s<>]+~i', $body, $m);
            $links = array_map(fn ($v) => [$v, 'feed'], $m[0]);
            $rows = [];
        } else {
            [$rows,$links] = $this->parser->parse($body, $url, $e->kind);
        }
        if ($e->kind === 'root') {
            $links[] = ['/sitemap.xml', 'archive'];
            $links[] = ['/feed/', 'feed'];
            $links[] = ['/rss.xml', 'feed'];
        }
        if ($e->kind === 'feed' && ! $rows && ! $links) {
            throw new RuntimeException('No feed entries');
        }
        $start = $state['row_offset'] ?? 0;
        $state['row_offset'] = $start + 48 < count($rows) ? $start + 48 : 0;
        foreach (array_slice($rows, $start, 48) as $r) {
            if (! is_string($r['url'] ?? null) || empty($r['url']) || ! is_string($r['title'] ?? null)) {
                continue;
            }
            try {
                $r['url'] = IntakeHttp::url($r['url'], $url);
            } catch (\Throwable) {
                continue;
            }
            if (parse_url($r['url'], PHP_URL_HOST) !== $root && $e->family !== 'gdelt') {
                continue;
            }
            if (! empty($r['canonical'])) {
                try {
                    $canonical = IntakeHttp::url($r['canonical'], $url);
                    if (parse_url($canonical, PHP_URL_HOST) === $root) {
                        $r['url'] = $canonical;
                    }
                } catch (\Throwable) {
                }
            }
            [$r['time'],$r['precision']] = IntakeParser::date($r['date'] ?: ($state['date'] ?? null));
            $r['modified'] = IntakeParser::date($r['modified'] ?? null)[0];
            if (($r['time'] ?? 0) > ($state['latest'] ?? 0)) {
                $count++;
            }
            if ($r['time']) {
                $state['latest'] = max($state['latest'] ?? 0, $r['time']);
                $state['oldest'] = min($state['oldest'] ?? PHP_INT_MAX, $r['time']);
            }
            if (! $r['date'] && ($state['timestamp_source'] ?? null) === 'gkg') {
                $r['precision'] = 900000;
                $r['timestamp_source'] = 'gkg';
            }
            if (! $r['body'] && $e->kind !== 'article') {
                $links[] = [$r['url'], 'article', $r['date']];
            }
            if (! $r['title']) {
                continue;
            }
            $this->intake->ingest($e, $r + ['assets' => $state['assets'] ?? [], 'negative_group' => $state['negative_group'] ?? 'easy']);
        }
        $offset = $state['offset'] ?? 0;
        foreach (array_slice($links, $offset, 250) as $link) {
            [$href,$kind] = $link;
            try {
                $next = IntakeHttp::url($href, $url);
            } catch (\Throwable) {
                continue;
            }
            $dest = parse_url($next, PHP_URL_HOST);
            if ($next === $url || preg_match('/(^|\.)(twitter\.com|facebook\.com|x\.com|reddit\.com|instagram\.com|t\.me|youtube\.com|linkedin\.com)$/D', $dest)) {
                continue;
            }
            if ($e->family !== 'directory' && $dest !== $root && ! str_ends_with($dest, '.'.$root)) {
                continue;
            }
            $history = $e->history || $kind === 'archive';
            $this->intake->register($next, $e->family === 'directory' ? 'publication' : $e->family, $e->trusted && $dest === $root, $kind,
                ['parent' => $e->id, 'origin' => $state['origin'] ?? null, 'date' => $link[2] ?? null, 'assets' => $state['assets'] ?? [], 'negative_group' => $state['negative_group'] ?? 'easy'], $history);
        }
        $state['offset'] = $offset + 250 < count($links) ? $offset + 250 : 0;

        return $count;
    }

    private function gdelt(object $e, array &$state): void
    {
        if (! config('gdelt.enabled')) {
            throw new RuntimeException('Disabled');
        }
        $batch = app(GdeltClient::class)->latestGkg();
        if (preg_match('/^(\d{14})/', $batch['file'], $ts) && (IntakeParser::date($ts[1])[0] ?? 0) < now()->getTimestampMs() - 86400000) {
            throw new RuntimeException('Stale GKG');
        }
        if ($batch['md5'] === ($state['batch'] ?? null)) {
            return;
        }
        $bytes = Http::timeout(20)->withoutRedirecting()->get($batch['url'])->throw()->body();
        if (strlen($bytes) !== $batch['size'] || md5($bytes) !== $batch['md5']) {
            throw new RuntimeException('Wrong GKG archive');
        }
        $path = sys_get_temp_dir().'/gkg-'.bin2hex(random_bytes(16)).'.zip';
        try {
            file_put_contents($path, $bytes);
            $archive = new \PharData($path);
            foreach ($archive as $entry) {
                if (! $entry->isFile() || ! str_ends_with(strtolower($entry->getFilename()), '.gkg.csv') || $entry->getSize() > config('gdelt.max_gkg_bytes')) {
                    continue;
                }
                foreach ($entry->openFile() as $line) {
                    $c = explode("\t", $line);
                    if (count($c) < 27 || ! preg_match('~<PAGE_TITLE>(.*?)</PAGE_TITLE>~', $c[26], $m)) {
                        continue;
                    }
                    $title = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5);
                    $strong = preg_match('/bitcoin|blockchain|cryptocurr|crypto\b|ethereum|solana|stablecoin|vitalik buterin|econ_bitcoin|binance|coinbase|ndax|bitso|kraken|cripto(moneda)?/iu', $title.' '.$c[8].' '.$c[11].' '.$c[13]);
                    if (! $strong && hexdec(substr(hash('sha256', $c[4]), 0, 4)) >= 328) {
                        continue;
                    }
                    [$time,$precision] = IntakeParser::date($c[1]);
                    if (! $time || $time < now()->getTimestampMs() - 86400000) {
                        continue;
                    }
                    try {
                        $url = IntakeHttp::url($c[4]);
                    } catch (\Throwable) {
                        continue;
                    }
                    $this->intake->ingest($e, ['url' => $url, 'title' => $title, 'time' => $time, 'precision' => 900000, 'timestamp_source' => 'gkg',
                        'tone' => explode(',', $c[15])[0], 'entities' => explode(';', $c[11].';'.$c[13])]);
                    $state['latest'] = max($state['latest'] ?? 0, $time);
                    if ($strong) {
                        $this->intake->register($url, 'gdelt', false, 'article', ['date' => $c[1], 'timestamp_source' => 'gkg']);
                    }
                }
                $state['batch'] = $batch['md5'];

                return;
            }
            throw new RuntimeException('No usable GKG entry');
        } finally {
            @unlink($path);
        }
    }
}
