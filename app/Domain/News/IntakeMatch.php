<?php

namespace App\Domain\News;

final class IntakeMatch
{
    /*
     * The Nilsimsa permutation and rolling trigrams use [Diffeo's py-nilsimsa](https://github.com/diffeo/py-nilsimsa).
     *
     *
     * Copyright (c) 2012-2014 Diffeo, Inc.
     *
     * Permission is hereby granted, free of charge, to any person obtaining a copy
     * of this software and associated documentation files (the "Software"), to deal
     * in the Software without restriction, including without limitation the rights
     * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
     * copies of the Software, and to permit persons to whom the Software is
     * furnished to do so, subject to the following conditions:
     *
     * The above copyright notice and this permission notice shall be included in
     * all copies or substantial portions of the Software.
     *
     * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
     * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
     * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
     * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
     * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
     * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN
     * THE SOFTWARE.
     */
    private const PERMUTATION = '02D69E6FF91D04ABD022161FD873A1AC3B7062961E6E8F399D05144AA6BEAE0ECFB99C9AC76813E12DA4EB518D646B5023800341ECBB71CC7A867F98F2365EEE8ECE4FB832B65F59DC1B314C7BF063016CBA07E81277493CDA46FE2F791C9B30E300067E2E0F383321ADA554CAA729FC5A47697DC595B5F40B90A3816D255535F575740A26BF195C1AC6FF995D84AA663EAF78B32043C1ED24EAE63F18F3A04257085360C3C0834082D709BD442A67A893E0C2569FD9DD8515B48A27289276DEEFF8B2B7C93D45944B110D65D5348B910CFA87E97C5BB14DE5D4CB10A21789BCDBB0E2978852F748D3612C3A2BD18CFBF1CDE46AE7A9FDC437C8D2F6DF58724E';

    public const VERSION = 'news-match-1';

    private const TRIPLES = [[0, 1, 2], [0, 1, 3], [0, 2, 3], [0, 1, 4], [0, 2, 4], [0, 3, 4], [4, 1, 0], [4, 3, 0]];

    public static function fingerprint(string $s): array
    {
        $votes = array_fill(0, 64, 0);
        foreach (explode(' ', $s) as $token) {
            $bits = hash('xxh64', $token, true);
            for ($i = 0; $i < 64; $i++) {
                $votes[$i] += (ord($bits[$i >> 3]) >> ($i % 8)) & 1 ? 1 : -1;
            }
        }
        $counts = array_fill(0, 256, 0);
        $t = hex2bin(self::PERMUTATION);
        $len = strlen($s);
        for ($i = 2; $i < $len; $i++) {
            foreach (self::TRIPLES as $n => [$a,$b,$c]) {
                if ($i < max($a, $b, $c)) {
                    break;
                }
                $x = ord($s[$i - $a]);
                $y = ord($s[$i - $b]);
                $z = ord($s[$i - $c]);
                $slot = ((ord($t[($x + $n) & 255]) ^ (ord($t[$y]) * (2 * $n + 1))) + ord($t[$z ^ ord($t[$n])])) & 255;
                $counts[$slot]++;
            }
        }
        $pack = static function (array $counts, int $low): string {
            $bytes = str_repeat("\0", count($counts) / 8);
            foreach ($counts as $i => $count) {
                if ($count > $low) {
                    $bytes[$i >> 3] = chr(ord($bytes[$i >> 3]) | (1 << ($i % 8)));
                }
            }

            return bin2hex(strrev($bytes));
        };

        return [hash('sha256', $s), $pack($votes, 0), $pack($counts, intdiv(array_sum($counts), 256))];
    }

    public static function distance(string $a, string $b): int
    {
        return array_sum(array_map(static fn ($c) => substr_count(decbin(ord($c)), '1'), str_split(hex2bin($a) ^ hex2bin($b))));
    }

    public static function norm(string $s): string
    {
        $s = mb_strtolower(\Normalizer::normalize($s, \Normalizer::FORM_KC) ?: $s);
        $s = preg_replace('/\b(retraits?|retiros?|withdrawals?)\b/u', 'withdrawal', $s);
        $s = preg_replace('/\b(actualizaci[oó]n|mise à niveau|upgrades?)\b/u', 'upgrade', $s);
        $s = preg_replace('/\b(desarrolladores|développeurs)\b/u', 'developers', $s);
        $s = preg_replace('/\b(anuncian|annoncent)\b/u', 'announce', $s);

        return trim(preg_replace('/[^\pL\pN%$]+/u', ' ', $s));
    }

    public static function keys(array $d): array
    {
        $keys = array_merge(['head:'.$d['hf'][0]], isset($d['url_hash']) ? ['url:'.$d['url_hash']] : [], $d['assets'], $d['entities'], array_map(fn ($x) => 'id:'.$x, $d['ids']));
        foreach (explode(' ', $d['headline']) as $term) {
            if (mb_strlen($term) >= 7) {
                $keys[] = 'w:'.$term;
            }
        }
        if ($d['text'] !== '') {
            $keys[] = 'exact:'.$d['bf'][0];
            foreach (str_split($d['bf'][1], 4) as $i => $band) {
                $keys[] = "b$i:".$band;
            }
        }

        return array_values(array_unique($keys));
    }

    private static function jac(array $a, array $b, array $idf = []): ?float
    {
        if (! $a || ! $b) {
            return null;
        }
        $weight = fn ($set) => array_sum(array_map(fn ($x) => $idf[$x] ?? 1, array_unique($set)));

        return $weight(array_intersect($a, $b)) / $weight([...$a, ...$b]);
    }

    private static function shingles(string $s): array
    {
        $w = explode(' ', $s);
        $a = [];
        for ($i = 4; $i < count($w); $i++) {
            $a[] = implode(' ', array_slice($w, $i - 4, 5));
        }

        return $a;
    }

    private static function cosine(string $a, string $b, array $idf): ?float
    {
        if ($a === '' || $b === '') {
            return null;
        }
        $vec = static function ($s) use ($idf) {
            $v = [];
            foreach (array_count_values(explode(' ', $s)) as $k => $n) {
                $v[$k] = (1 + log($n)) * ($idf[$k] ?? 1);
            }

            return $v;
        };
        $x = $vec($a);
        $y = $vec($b);
        $dot = fn ($x, $y) => array_sum(array_map(fn ($k) => $x[$k] * ($y[$k] ?? 0), array_keys($x)));

        return min(1, $dot($x, $y) / sqrt($dot($x, $x) * $dot($y, $y)));
    }

    public static function compare(array $a, array $b, array $idf = []): array
    {
        $hours = abs($a['time'] - $b['time']) / 3600000;
        $x = $a['headline'];
        $y = $b['headline'];
        $conflict = $a['ids'] && $b['ids'] && ! array_intersect($a['ids'], $b['ids']);
        foreach ([['suspend|halt|suspende', 'resum|restor|reanud|reprend'], ['approv|aprobad|approuv', 'reject|rechaz|refus'], ['list', 'delist'], ['confirm', 'deni|deny|desmient'], ['increas', 'decreas'], ['open', 'clos'], ['discover', 'resolv|patch']] as [$u,$v]) {
            $match = fn ($word, $s) => preg_match('/\b('.$word.')/u', $s);
            if (($match($u, $x) && $match($v, $y)) || ($match($v, $x) && $match($u, $y))) {
                $conflict = true;
            }
        }
        $deny = '/\b(no|not|never|denies|deny|pas|nunca|false|hoax)\b/u';
        if (preg_match($deny, $x) !== preg_match($deny, $y)) {
            $conflict = true;
        }
        $weights = [20, 15, 25, 20, 20];
        $parts = [self::jac($a['assets'], $b['assets']), 2 ** (-$hours / 6), self::jac($a['entities'], $b['entities'], $idf), self::cosine($x, $y, $idf), self::cosine($a['text'], $b['text'], $idf)];
        $coverage = $score = $hits = 0;
        foreach ($parts as $i => $value) {
            if ($value !== null) {
                $coverage += $weights[$i];
                $score += $weights[$i] * $value;
                if ($i !== 1 && $value >= .60) {
                    $hits++;
                }
            }
        }
        $score /= $coverage;
        $duplicate = false;
        if (min(strlen($a['text']), strlen($b['text'])) >= 160) {
            $sim = self::distance($a['bf'][1], $b['bf'][1]);
            $nil = self::distance($a['bf'][2], $b['bf'][2]);
            $duplicate = $a['bf'][0] === $b['bf'][0] || ($sim <= 8 && $nil <= 40 && self::jac(self::shingles($a['text']), self::shingles($b['text'])) >= ($sim <= 3 && $nil <= 20 ? .65 : .80));
        }
        $sameUrl = isset($a['url_hash']) && $a['url_hash'] === ($b['url_hash'] ?? null);
        if ($hours <= 72 && $sameUrl && $parts[3] >= .80) {
            $duplicate = true;
        }
        if ($hours <= 24 && $x === $y && count(array_unique(explode(' ', $x))) >= 8 && (! $a['text'] || ! $b['text'])) {
            $duplicate = true;
        }
        $within = $hours <= 72 || (bool) array_intersect($a['ids'], $b['ids']);
        $merge = ! $conflict && ($duplicate || ($within && $hits >= 2 && $coverage >= 60 && $score >= .85));

        return ['version' => self::VERSION] + compact('parts', 'coverage', 'score', 'hits', 'duplicate', 'merge', 'conflict');
    }
}
