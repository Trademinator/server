<?php

namespace App\Domain\News;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class HistoricalSources
{
    public function __construct(private EventArchive $archive, private EventSources $sources, private BlockTracker $blocks) {}

    public function seed(): void
    {
        $bls = app(BlsCalendar::class);
        foreach (json_decode(file_get_contents(resource_path('data/sei-history.json')), true, flags: JSON_THROW_ON_ERROR) as [$date,$report,$ref]) {
            $year = substr($date, 0, 4);
            $this->archive->save($bls->normalize(['title' => "$report for $ref", 'url' => "https://www.bls.gov/schedule/$year/home.htm", 'category' => 'economic', 'date' => (new DateTimeImmutable($date, new DateTimeZone('America/New_York')))->format('c')]));
        }
        // The live BLS feed frequently rejects non-browser requests. Replay its verified local snapshot as releases mature.
        foreach (json_decode(file_get_contents(resource_path('data/bls-releases.json')), true, flags: JSON_THROW_ON_ERROR)['releases'] as [$date,$title]) {
            $this->archive->save($bls->normalize(['title' => $title, 'url' => BlsCalendar::URL, 'category' => 'economic', 'date' => (new DateTimeImmutable($date, new DateTimeZone('America/New_York')))->format('c')]));
        }
        $url = 'https://blog.kraken.com/news/bitcoin-cash-and-a-critical-alert-for-bitcoin-margin-traders';
        $this->archive->save(['id' => $url, 'url' => $url, 'title' => 'Kraken BTC/BCH balance snapshot', 'assets' => ['BTC', 'BCH'], 'exchange' => 'kraken', 'support' => true, 'ratio' => '1:1', 'category' => 'chain_split', 'date' => '2017-08-01T12:20:00Z', 'date_only' => true], strtotime('2017-07-28 UTC'));
        if (! DB::table('sei_events')->where('family', hash('sha256', 'chain_split|ETH|1920000'))->exists()) {
            $this->archive->save($this->dao(), strtotime('2016-07-16 UTC'));
        }
        $keys = ['articles', 'ETH:1920000', 'BTC:210000', 'BTC:420000', 'BTC:630000', 'BTC:840000', 'binance:161', 'binance:48', 'binance:157'];
        foreach (config('scheduled.feeds') as $url => $kind) {
            if ($url !== BlsCalendar::URL && in_array($kind, ['fed', 'ics'], true)) {
                $keys[] = $url;
            }
        }
        foreach ($keys as $key) {
            DB::table('sei_sources')->insertOrIgnore(['source' => $key, 'checkpoint' => '{}', 'due' => 0]);
        }
    }

    private function dao(): array
    {
        return ['id' => 'dao-1920000', 'url' => 'https://blog.ethereum.org/2016/07/15/to-fork-or-not-to-fork', 'confirmation' => 'https://blog.ethereum.org/2016/07/20/hard-fork-completed', 'title' => 'Ethereum DAO fork', 'category' => 'chain_split', 'assets' => ['ETH', 'ETC'], 'height' => 1920000, 'date' => '2016-07-20', 'date_only' => true, 'executed' => true];
    }

    public function advance(): void
    {
        $now = now()->timestamp;
        $r = DB::table('sei_sources')->where('due', '<=', $now)->orderBy('due')->orderBy('source')->first();
        if (! $r) {
            return;
        }
        $q = DB::table('sei_sources')->where('source', $r->source);
        if (! (clone $q)->where('due', $r->due)->update(['due' => $now + 300])) {
            return;
        }
        $c = json_decode($r->checkpoint, true);
        try {
            $key = $r->source;
            if ($key === 'articles') {
                $delay = $this->articles($c);
            } elseif (str_starts_with($key, 'https://')) {
                $kind = config('scheduled.feeds')[$key] ?? throw new RuntimeException('Removed source');
                $body = $this->sources->fetch($key);
                $rows = $kind === 'fed' ? $this->sources->fed($body, $key, true) : $this->sources->calendar($body, $key, true);
                foreach ($rows as $row) {
                    $this->archive->save($row);
                }
                $c = ['rows' => count($rows)];
                $delay = 604800;
            } else {
                [$type,$id] = explode(':', $key);
                $delay = $type === 'binance' ? $this->catalogue((int) $id, $c) : $this->chain($type, (int) $id, $c);
            }
            $q->update(['checkpoint' => json_encode($c, JSON_THROW_ON_ERROR), 'error' => null, 'due' => $now + $delay]);
        } catch (Throwable $e) {
            $q->update(['error' => class_basename($e).' '.(int) $e->getCode(), 'due' => $now + 86400]);
        }
    }

    private function articles(array &$c): int
    {
        $rows = DB::table('news_articles')->where('id', '>', $c['cursor'] ?? 0)->orderBy('id')->limit(500)->get(['id', 'title', 'url', 'published_ms']);
        foreach ($rows as $r) {
            $c['cursor'] = $r->id;
            if (! $r->published_ms || ! $this->sources->official($r->url) || ! preg_match('/fork|upgrade|airdrop|halving|unlock|migration|maintenance|listing|rate decision/i', $r->title)) {
                continue;
            }
            // A discovery record is only a pointer. Verify the original publisher again.
            try {
                $row = app(IntakeParser::class)->parse($this->sources->fetch($r->url), $r->url, 'article')[0][0] ?? [];
                $row['url'] = $r->url;
                $notice = $this->sources->article($row, true);
                if ($notice && ! empty($notice['date'])) {
                    [$ms,$precision] = IntakeParser::date(($row['modified'] ?? null) ?: ($row['date'] ?? ''));
                    $notice['date_only'] = $precision >= 86400000;
                    $known = (int) ceil(max($r->published_ms, $ms + $precision - 1) / 1000);
                    $this->archive->save($notice, $known);
                }
            } catch (RuntimeException|\InvalidArgumentException $error) {
                if ($error instanceof QueryException) {
                    throw $error;
                }
                $c['unverified'] = ($c['unverified'] ?? 0) + 1;
            }

            return 60;
        }
        if (count($rows) < 500) {
            $c['cursor'] = 0;

            return 604800;
        }

        return 60;
    }

    private function catalogue(int $id, array &$c): int
    {
        $page = $c['page'] ?? 1;
        if (empty($c['codes'])) {
            $data = json_decode($this->sources->fetch("https://www.binance.com/bapi/composite/v1/public/cms/article/list/query?type=1&catalogId=$id&pageNo=$page&pageSize=20"), true, 64, JSON_THROW_ON_ERROR);
            $articles = $data['data']['catalogs'][0]['articles'] ?? $data['data']['articles'] ?? throw new RuntimeException('Missing catalogue');
            if (! $articles) {
                $c = [];

                return 604800;
            }
            $c['codes'] = array_values(array_filter(array_column($articles, 'code'), fn ($code) => preg_match('/^[a-f0-9]{32}$/D', $code)));
            if (! $c['codes']) {
                throw new RuntimeException('Invalid codes');
            }
            $c['page'] = $page + 1;

            return 60;
        }
        $code = array_shift($c['codes']);
        $data = json_decode($this->sources->fetch('https://www.binance.com/bapi/composite/v1/public/cms/article/detail/query?articleCode='.$code), true, 64, JSON_THROW_ON_ERROR)['data'] ?? [];
        if (($data['code'] ?? null) !== $code) {
            throw new RuntimeException('Wrong article');
        }
        $n = app(CryptoFeeds::class)->binance($data);
        if ($n) {
            $updated = $data['lastUpdateTime'] ?? null;
            $this->archive->save($n, is_int($updated) && $updated >= $data['publishDate'] ? (int) ceil($updated / 1000) : null);
        }

        return 60;
    }

    private function chain(string $asset, int $height, array &$c): int
    {
        $url = config('scheduled.chains.'.$asset) ?? throw new RuntimeException('Disabled');
        $btc = $asset === 'BTC';
        // PublicNode serves recent Ethereum blocks only without a subscription.
        if (! $btc && $url === 'https://ethereum-rpc.publicnode.com') {
            $url = 'https://eth.drpc.org';
        }
        if ($btc) {
            $info = $this->blocks->rpc($url, 'getblockchaininfo');
            if (($info['chain'] ?? null) !== 'main' || ($info['initialblockdownload'] ?? true) !== false) {
                throw new RuntimeException('Wrong chain');
            }
        } elseif ($this->blocks->rpc($url, 'eth_chainId') !== '0x1') {
            throw new RuntimeException('Wrong chain');
        }
        $windows = array_values(array_filter(ScheduledEvents::BEFORE, fn (int $m) => $btc ? $m >= 10 : $m <= 4320));
        $i = $c['index'] ?? 0;
        $minutes = $i ? $windows[$i - 1] : 0;
        $target = $height - (int) ceil(60 * $minutes / ($btc ? 600 : 15));
        if ($btc) {
            $hash = $this->blocks->rpc($url, 'getblockhash', [$target]);
            $b = $this->blocks->rpc($url, 'getblockheader', [$hash, true]);
            if (! preg_match('/^[a-f0-9]{64}$/D', $hash) || ($b['hash'] ?? null) !== $hash || ($b['confirmations'] ?? 0) < 6) {
                throw new RuntimeException('Unconfirmed');
            }
        } else {
            $b = $this->blocks->ethereum($url, '0x'.dechex($target));
        }
        if (($b['height'] ?? null) !== $target || ! is_int($b['time'] ?? null) || $b['time'] <= 0 || $b['time'] >= now()->timestamp) {
            throw new RuntimeException('Invalid checkpoint');
        }
        $c['headers'][$minutes] = array_intersect_key($b, array_flip(['height', 'hash', 'time']));
        $c['index'] = $i + 1;
        if ($i < count($windows)) {
            return 60;
        }
        $n = $btc ? ['id' => 'btc-'.$height, 'title' => 'Bitcoin halving', 'assets' => ['BTC'], 'category' => 'halving', 'height' => $height, 'executed' => true, 'protocol_rule' => true, 'url' => 'https://bitcoincore.org/'] : $this->dao();
        $n['date'] = gmdate('c', $c['headers'][0]['time']);
        $n['rpc_host'] = parse_url($url, PHP_URL_HOST);
        $n['checkpoints'] = $c['headers'];
        $this->archive->save($n, $btc ? min(array_column($c['headers'], 'time')) : strtotime('2016-07-16 UTC'));
        $c = ['index' => 0];

        return 2592000;
    }
}
