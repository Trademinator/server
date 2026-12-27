<?php

namespace App\Domain\News;

use DOMDocument;
use DOMXPath;
use RuntimeException;

/** Untrusted documents are parsed without entity loading, scripts or external resources. */
final class IntakeParser
{
    public static function date(?string $s): array
    {
        if (! $s || ! preg_match('/\d{4}/', $s) || strlen($s) > 96) {
            return [null, 1];
        }
        $ms = preg_match('/^\d{14}$/D', $s) ? 1000 : (preg_match('/\d\d:\d\d:\d\d/', $s) ? 1000 : (str_contains($s, ':') ? 60000 : 86400000));
        try {
            $d = new \DateTimeImmutable(trim($s), new \DateTimeZone('UTC'));
            if ($d->getLastErrors()) {
                return [null, 1];
            }

            return [$d->getTimestamp() * 1000, $ms];
        } catch (\Throwable) {
            return [null, 1];
        }
    }

    public function parse(string $body, string $url, string $kind): array
    {
        $flags = LIBXML_NONET | LIBXML_NO_XXE | LIBXML_NOERROR | LIBXML_NOWARNING;
        $rows = $links = [];
        if (str_starts_with(ltrim($body), '{')) {
            $data = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
            if (! isset($data['items'])) {
                throw new RuntimeException('Unsupported JSON feed');
            }
            foreach ($data['items'] as $v) {
                $rows[] = ['url' => $v['url'] ?? '', 'title' => $v['title'] ?? '', 'date' => $v['date_published'] ?? '',
                    'body' => strip_tags($v['content_text'] ?? $v['content_html'] ?? ''), 'modified' => $v['date_modified'] ?? ''];
            }
            if (! empty($data['next_url'])) {
                $links[] = [$data['next_url'], 'archive'];
            }

            return [$rows, $links];
        }
        $d = new DOMDocument;
        $xml = preg_match('/^\s*(?:<\?xml|<(?:rss|feed|urlset|sitemapindex|rdf:RDF)\b)/i', $body);
        if (! $body || ! ($xml ? $d->loadXML($body, $flags) : $d->loadHTML('<?xml encoding="UTF-8">'.$body, $flags))) {
            throw new RuntimeException('Invalid publication document');
        }
        $q = new DOMXPath($d);
        $first = static fn ($path, $node = null) => trim($q->evaluate("string($path)", $node));
        if ($xml) {
            if ($d->doctype) {
                throw new RuntimeException('XML DOCTYPE refused');
            }
            foreach ($q->query('//*[local-name()="entry" or local-name()="item"]') as $node) {
                $tag = fn ($n) => $first('./*[local-name()="'.$n.'"]', $node);
                $link = $first('./*[local-name()="link" and (not(@rel) or @rel="alternate")]/@href', $node) ?: $tag('link');
                $rows[] = ['title' => strip_tags($tag('title')), 'url' => $link, 'date' => $tag('pubDate') ?: $tag('published') ?: $tag('date'),
                    'modified' => $tag('updated'), 'body' => strip_tags($tag('encoded') ?: $tag('content'))];
            }
            foreach ($q->query('//*[local-name()="loc"]') as $node) {
                $href = trim($node->textContent);
                $index = $node->parentNode->localName === 'sitemap';
                if ($index || preg_match('~blog|news|announcement|security|press|article|/\d{4}/~i', $href)) {
                    $links[] = [$href, $index ? 'archive' : 'article'];
                }
            }
            foreach ($q->query('//*[local-name()="link" and @rel="next"]/@href') as $node) {
                $links[] = [$node->nodeValue, 'archive'];
            }
            if (! $links && ! $rows) {
                throw new RuntimeException('Empty or unsupported XML');
            }

            return [$rows, $links];
        }
        $json = [];
        foreach ($q->query('//script[@type="application/ld+json"]') as $node) {
            $a = json_decode($node->textContent, true, 32);
            if (! is_array($a)) {
                continue;
            }
            foreach ($a['@graph'] ?? [$a] as $item) {
                if (is_array($item) && isset($item['datePublished'])) {
                    $json = $item;
                }
            }
        }
        foreach ($q->query('//script|//style|//iframe|//form|//footer|//nav|//aside|//noscript') as $n) {
            $n->parentNode->removeChild($n);
        }
        if ($kind === 'article') {
            $article = $first('//article') ?: $first('//main');
            $date = $json['datePublished'] ?? ($first('//meta[@property="article:published_time"]/@content') ?: $first('//time/@datetime'));
            $rows[] = ['url' => $url, 'title' => $json['headline'] ?? ($first('//h1') ?: $first('//title')), 'body' => $article, 'date' => $date,
                'modified' => $json['dateModified'] ?? $first('//meta[@property="article:modified_time"]/@content'),
                'language' => $first('/html/@lang'), 'canonical' => $first('//link[@rel="canonical"]/@href')];
        } else {
            foreach ($q->query('//link[@href]|//a[@href]') as $node) {
                $href = $node->getAttribute('href');
                $rel = $node->getAttribute('rel');
                $type = $node->getAttribute('type');
                if (! $href || str_starts_with($href, '#')) {
                    continue;
                }
                if (preg_match('~rss|atom|feed\+json~i', $type) || preg_match('~/(rss|feed|atom)(?:\.xml|/|$)~i', $href)) {
                    $links[] = [$href, 'feed'];
                } elseif ($rel === 'next' || preg_match('~[?&]page=\d+|/page/\d+|/archive~i', $href)) {
                    $links[] = [$href, 'archive'];
                } elseif ($kind === 'directory' && ! str_contains($href, 'feedspot.com')) {
                    $links[] = [$href, 'root'];
                } elseif (preg_match('~/(?:blog|news|security|press|announcements?|updates?|notices)(/)?$~i', $href)) {
                    $links[] = [$href, 'listing'];
                } elseif (preg_match('~/(?:blog|news|security|press|announcements?|updates?|notices|articles?)/[^?#]+~i', $href)) {
                    $links[] = [$href, 'article'];
                }
            }
        }

        return [$rows, array_values(array_unique($links, SORT_REGULAR))];
    }
}
