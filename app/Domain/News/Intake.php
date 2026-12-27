<?php

namespace App\Domain\News;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class Intake
{
    public const FAMILIES = ['project', 'exchange', 'publication', 'gdelt', 'coingecko', 'negative', 'directory'];

    private ?array $dictionary = null;

    private ?array $idf = null;

    private ?IntakeLearning $learning = null;

    public function register(string $url, string $family, bool $trusted = false, string $kind = 'root', array $state = [], bool $history = false): int
    {
        $url = IntakeHttp::url($url);
        if (! in_array($family, self::FAMILIES, true)) {
            throw new \InvalidArgumentException('Invalid source family');
        }
        $digest = hash('sha256', $kind.'|'.$url);
        $row = ['digest' => $digest, 'url' => $url, 'family' => $family, 'trusted' => $trusted, 'kind' => $kind, 'state' => json_encode($state, JSON_THROW_ON_ERROR),
            'history' => $history, 'live' => ! $history, 'created_at' => now(), 'updated_at' => now()];
        DB::table('news_endpoints')->insertOrIgnore($row);
        $query = DB::table('news_endpoints')->where('digest', $digest);
        if ($trusted) {
            $query->update(['trusted' => true, 'family' => $family]);
        }
        if ($family === 'project' && $kind === 'root' && in_array($state['origin'] ?? null, ['coingecko', 'ccxt'], true)) {
            $old = $query->first();
            $stored = json_decode($old->state, true);
            if ($old->family === 'project' && ! empty($state['assets']) && ($stored['assets'] ?? []) === $state['assets']
                && in_array($stored['origin'] ?? null, ['coingecko', 'ccxt'], true) && $stored['origin'] !== $state['origin'] && ! $old->trusted) {
                unset($stored['etag'],$stored['last-modified']);
                $query->update(['trusted' => true, 'next_ms' => 0, 'state' => json_encode($stored, JSON_THROW_ON_ERROR)]);
            }
        }

        return (int) $query->value('id');
    }

    public function extract(string $title, string $body, array $source): array
    {
        $title = mb_substr($title, 0, 500);
        $body = mb_substr($body, 0, 30000);
        $s = $title.' '.$body;
        $headline = IntakeMatch::norm($title);
        $text = IntakeMatch::norm($body);
        $assets = $source['assets'] ?? [];
        $this->dictionary ??= DB::table('coin_gecko_market_mappings')->whereNotNull('coin_id')->distinct()->get(['coin_name', 'coin_id', 'base_symbol'])->all();
        foreach ($this->dictionary as $coin) {
            if (($coin->coin_name && mb_strlen($coin->coin_name) > 3 && ! in_array(strtolower($coin->coin_name), ['near', 'link', 'chain', 'token', 'block', 'bitcoin cash token'])
                   && preg_match('/(?<![\pL\d])'.preg_quote($coin->coin_name, '/').'(?![\pL\d])/iu', $s))
                || preg_match('/(?:\$|\btoken )'.preg_quote($coin->base_symbol, '/').'\b|\b'.preg_quote($coin->base_symbol, '/').'\/(?:USD|CAD|MXN|USDT)\b/u', $s)) {
                $assets[] = $coin->coin_id;
            }
        }
        $assets = array_values(array_unique($assets));
        preg_match_all('/\b(?:CVE-\d{4}-\d{4,}|(?:eip|bip)[ -]?\d+|0x[a-f0-9]{40}(?:[a-f0-9]{24})?|[0-9]+:[0-9]{2}-cv-[0-9]+)\b/iu', $s, $found);
        $ids = array_unique(array_map(fn ($x) => str_replace(' ', '-', strtolower($x)), $found[0]));
        preg_match_all('/\b(?:[\p{Lu}][\p{Ll}]{1,30}\s){1,3}[\p{Lu}][\p{Ll}]{1,30}\b|\b(?:Kraken|Binance|NDAX|Bitso|SEC|Coinbase)\b/u', $s, $found);
        $entities = array_map([IntakeMatch::class, 'norm'], array_merge($found[0], $source['entities'] ?? []));
        $entities = array_values(array_slice(array_unique(array_filter(array_diff($entities, $assets))), 0, 40));
        $numeric = ['words' => substr_count($text, ' ') + 1, 'mentions' => count($assets), 'id_count' => count($ids)];
        if (preg_match('/([$€£])\s*([\d,.]+)\s*(million|billion|thousand)?/iu', $s, $m)) {
            $numeric['amount_'.$m[1]] = (float) str_replace(',', '', $m[2]) * (['million' => 1e6, 'billion' => 1e9, 'thousand' => 1e3][strtolower($m[3] ?? '')] ?? 1);
        }
        if (preg_match('/(-?\d+(?:\.\d+)?)\s*%/', $s, $m)) {
            $numeric['percent'] = (float) $m[1];
        }
        if (isset($source['tone'])) {
            $numeric['tone'] = (float) $source['tone'];
        }
        $language = strtolower(substr($source['language'] ?? '', 0, 2));
        if (! preg_match('/^[a-z]{2}$/', $language)) {
            $language = preg_match('/\b(les|une|des|dans|est|pour|avec)\b/u', $headline.' '.$text) ? 'fr' :
                (preg_match('/\b(las|una|los|del|para|como|que)\b/u', $headline.' '.$text) ? 'es' : 'en');
        }

        return compact('title', 'body', 'language', 'assets', 'ids', 'entities', 'numeric', 'headline', 'text') +
            ['hf' => IntakeMatch::fingerprint($headline), 'bf' => IntakeMatch::fingerprint($text)];
    }

    public function ingest(object $endpoint, array $data): ?int
    {
        $url = IntakeHttp::url($data['url']);
        $known = now()->getTimestampMs();
        $time = $data['time'] ?? null;
        if (! $time || $time > $known || $time < 1) {
            $time = null;
        }
        $p = $data['precision'] ?? 1000;
        $doc = $this->extract($data['title'], $data['body'] ?? '', $data);
        if (! $doc['headline']) {
            return null;
        }
        $strong = (bool) ($doc['assets'] || preg_match('/\b(bitcoin|ethereum|crypto|cryptocurrenc\w+|blockchain|bitcoiners|criptomonedas?|cryptomonnaies?|satoshi|stablecoins?|vitalik buterin|defi)\b/u', $doc['headline'].' '.$doc['text']));
        $score = ($this->learning ??= app(IntakeLearning::class))->score($doc);
        $positive = $endpoint->trusted && (in_array($endpoint->family, ['project', 'publication', 'coingecko']) || ($endpoint->family === 'exchange' && $strong));
        $negative = $endpoint->trusted && $endpoint->family === 'negative' && ! $strong;
        $label = $positive ? 'relevant' : ($negative ? 'irrelevant' : 'unknown');
        $pertinent = $positive || ($endpoint->family !== 'negative' && ($strong || $score >= .90));
        $hash = hash('sha256', $url);
        $digest = hash('sha256', $hash.'|'.$doc['hf'][0].'|'.$doc['bf'][0].'|'.(($data['timestamp_source'] ?? null) === 'gkg' ? 'gkg' : $time));
        $modified = $data['modified'] ?? 0;
        $available = $modified > $time ? $known : ($time ?: $known);
        $doc['url_hash'] = $hash;
        $doc['time'] = $time;
        $doc['modified'] = $modified;
        $doc['timestamp_source'] = $data['timestamp_source'] ?? 'publisher';
        $doc['negative_group'] = $data['negative_group'] ?? 'easy';
        $content = base64_encode(gzencode($doc['body'], 6));
        unset($doc['body'],$doc['text']);

        return DB::transaction(function () use ($digest, $time, $known, $available, $url, $hash, $content, $doc, $label, $pertinent, $endpoint, $score, $p) {
            $this->lock();
            $old = DB::table('news_articles')->where('digest', $digest)->first();
            if ($old) {
                if (! $old->manual && $old->label === 'unknown' && $label === 'relevant') {
                    if ($old->event_id || ! $time) {
                        DB::table('news_articles')->where('id', $old->id)->update(['label' => $label]);
                    } else {
                        $this->assign($old->id, $label);
                    }
                }

                return $old->id;
            }
            $earlier = DB::table('news_articles')->where('url_hash', $hash)->orderBy('id')->first();
            if ($earlier && ! ($earlier->precision_ms > 60000 && $p <= 60000)) {
                $available = $known;
            }
            $id = DB::table('news_articles')->insertGetId(['endpoint_id' => $endpoint->id, 'url' => $url, 'url_hash' => $hash, 'digest' => $digest,
                'title' => $doc['title'], 'language' => $doc['language'], 'published_ms' => $time, 'known_ms' => $known, 'available_ms' => $available, 'precision_ms' => $p,
                'label' => $label, 'historical' => $endpoint->history || ($time && $known - $time > 86400000), 'score' => $score, 'content' => $content, 'meta' => json_encode($doc, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now()]);
            if ($pertinent && $time) {
                $this->assign($id, $label);
            }

            return $id;
        }, 3);
    }

    private function lock(): void
    {
        DB::table('news_intake_state')->where('key', 'serial')->lockForUpdate()->firstOrFail();
    }

    public function correct(int $articleId, string $label, ?string $eventId = null): void
    {
        if (! in_array($label, ['relevant', 'irrelevant', 'unknown'], true)) {
            throw new \InvalidArgumentException('Invalid correction');
        }
        DB::transaction(function () use ($articleId, $label, $eventId) {
            $this->lock();
            $item = DB::table('news_articles')->find($articleId);
            if (! $item || ($label === 'relevant' && ! $item->published_ms)) {
                throw new \InvalidArgumentException('Missing article or timestamp');
            }
            $this->attach($item, null, null, ['manual' => true], $label);
            if ($item->event_id) {
                $this->refresh($item->event_id);
            }
            if ($label === 'relevant') {
                $this->assign($item->id, $label, $eventId);
            }
        }, 3);
    }

    public static function read(object $r): array
    {
        $d = json_decode($r->meta, true, flags: JSON_THROW_ON_ERROR);
        $d['body'] = gzdecode(base64_decode($r->content));
        $d['text'] = IntakeMatch::norm($d['body']);

        return $d;
    }

    private function assign(int $id, string $label, ?string $force = null): void
    {
        $item = DB::table('news_articles')->find($id);
        $doc = self::read($item);
        $matches = [];
        $this->idf ??= json_decode(DB::table('news_intake_state')->where('key', 'idf')->value('value') ?? '[]', true);
        if ($force && $force !== 'new') {
            $event = DB::table('news_events')->where('active', true)->find($force);
            if (! $event) {
                throw new \InvalidArgumentException('Unknown event');
            }
            $matches[$force] = ['manual' => true];
        } elseif (! $force) {
            $near = $any = [];
            foreach (IntakeMatch::keys($doc) as $key) {
                if (str_starts_with($key, 'id:') || str_starts_with($key, 'exact:') || preg_match('/^b\d:/', $key)) {
                    $any[] = sha1($key);
                } else {
                    $near[] = sha1($key);
                }
            }
            $candidates = DB::table('news_match_keys')->where(function ($q) use ($near, $doc) {
                $q->whereIn('term', $near)->whereBetween('at', [$doc['time'] - 259200000, $doc['time'] + 259200000]);
            })->orWhereIn('term', $any)->select('event_id')->distinct();
            $refs = DB::table('news_events')->whereIn('id', $candidates)->where('active', true)->select('ref_article');
            foreach (DB::table('news_articles')->whereIn('id', $refs)->cursor() as $ref) {
                $e = IntakeMatch::compare($doc, self::read($ref), $this->idf);
                if ($e['merge']) {
                    $matches[$ref->event_id] = $e;
                }
            }
        }
        $event = count($matches) === 1 ? array_key_first($matches) : (string) Str::uuid();
        $decision = $matches[$event] ?? ['new' => true, 'ambiguous' => count($matches) > 1];
        if (! isset($matches[$event])) {
            DB::table('news_events')->insert(['id' => $event, 'ref_article' => $id, 'title' => $item->title, 'published_ms' => $item->published_ms,
                'precision_ms' => $item->precision_ms, 'first_seen_ms' => $item->known_ms, 'coverage' => count($matches) > 1 ? 'pending' : 'partial', 'created_at' => now(), 'updated_at' => now()]);
        }
        $report = $id;
        if (! empty($decision['duplicate'])) {
            $report = DB::table('news_events')->where('id', $event)->value('ref_article');
        }
        $this->attach($item, $event, $report, $decision, $label);
        $this->refresh($event);
    }

    private function attach(object $row, ?string $id, ?int $report, array $decision, string $label): void
    {
        $ms = now()->getTimestampMs();
        $e = json_encode($decision, JSON_THROW_ON_ERROR);
        DB::table('news_articles')->where('id', $row->id)->update(['event_id' => $id, 'report_id' => $report, 'label' => $label,
            'manual' => $row->manual || isset($decision['manual']), 'evidence' => $e, 'updated_at' => now()]);
        DB::table('news_memberships')->insert(['article_id' => $row->id, 'event_id' => $id, 'report_id' => $report, 'recorded_ms' => $ms, 'decision' => $e]);
    }

    private function refresh(string $event): void
    {
        $q = DB::table('news_events')->where('id', $event);
        $current = $q->firstOrFail();
        $members = DB::table('news_articles')->where('event_id', $event);
        $ref = (clone $members)->orderByRaw('case when precision_ms <= 60000 then 0 else 1 end')->orderBy('published_ms')->orderBy('precision_ms')->orderByRaw('length(content) desc')->orderBy('digest')->first();
        $update = ['active' => (bool) $ref, 'updated_at' => now(), 'revision' => DB::raw('revision+1')];
        DB::table('news_match_keys')->where('event_id', $event)->delete();
        if (! $ref) {
            $q->update($update);
            NewsWindows::changed($event);

            return;
        }
        $doc = self::read($ref);
        foreach (IntakeMatch::keys($doc) as $key) {
            $keys[] = ['event_id' => $event, 'term' => sha1($key), 'at' => $ref->published_ms];
        }
        if (! empty($keys)) {
            DB::table('news_match_keys')->insertOrIgnore($keys);
        }
        if ($ref->id != $current->ref_article) {
            if ($ref->report_id != $ref->id) {
                $this->attach($ref, $event, $ref->id, ['reference' => true], $ref->label);
            }
            foreach ((clone $members)->where('id', '!=', $ref->id)->where('manual', false)->lazyById(50) as $row) {
                $e = IntakeMatch::compare($doc, self::read($row), $this->idf ?? []);
                if (! $e['merge']) {
                    $this->attach($row, null, null, ['revalidate' => true], $row->label);
                    $this->assign($row->id, $row->label, 'new');
                } elseif ($row->report_id != ($e['duplicate'] ? $ref->id : $row->id)) {
                    $this->attach($row, $event, $e['duplicate'] ? $ref->id : $row->id, $e, $row->label);
                }
            }
        }
        $coverage = $ref->historical || $ref->precision_ms > 60000 ? 'partial' : 'verified';
        if ($current->coverage === 'pending' && ! $ref->manual) {
            $coverage = 'pending';
        }
        $q->update($update + ['ref_article' => $ref->id, 'title' => $ref->title, 'published_ms' => $ref->published_ms, 'precision_ms' => $ref->precision_ms,
            'first_seen_ms' => $members->min('known_ms'), 'coverage' => $coverage]);
        NewsWindows::changed($event);
    }

    public function snapshot(string $eventId, int $atMs): ?array
    {
        $event = DB::table('news_events')->where('active', true)->find($eventId);
        if (! $event || $event->published_ms > $atMs || $event->coverage === 'pending') {
            return null;
        }
        $items = DB::table('news_articles')->where('event_id', $eventId)->where('available_ms', '<=', $atMs)->where('published_ms', '<=', $atMs)
            ->orderBy('published_ms')->orderBy('known_ms')->orderBy('id')->limit(32)->get();
        $reports = [];
        $doc = null;
        foreach ($items as $item) {
            $x = self::read($item);
            if (! isset($reports[$item->report_id]) ||
                ($reports[$item->report_id]['body'] === '' && $x['body'] !== '' && $x['url_hash'] === $reports[$item->report_id]['url_hash'])) {
                $reports[$item->report_id] = $x;
            }
            if ($atMs === $event->published_ms) {
                break;
            }
        }
        foreach (array_slice($reports, 0, 4) as $x) {
            if (! $doc) {
                $doc = $x;
            } elseif ($atMs > $event->published_ms) {
                $doc['assets'] = array_values(array_unique(array_merge($doc['assets'], $x['assets'])));
                $doc['entities'] = array_values(array_unique(array_merge($doc['entities'], $x['entities'])));
                $doc['body'] .= "\n".$x['body'];
            }
            if ($atMs === $event->published_ms) {
                break;
            }
        }
        if (! $doc) {
            return null;
        }
        $doc['numeric']['reports'] = count($reports);

        return array_intersect_key($doc, array_flip(['title', 'body', 'assets', 'entities', 'numeric', 'language']));
    }
}
