<?php

namespace App\Domain\News;

use App\Domain\Intelligence\ComparisonDigest;

/**
 * Sparse source features. Vocabulary, document frequencies and robust scalers
 * are immutable per fit. A new word can never shift an existing dimension.
 */
final class NewsFeatures
{
    public const VERSION = 'news-terms-v1';

    private const GROUPS = [1 => 'h', 2 => 'hb', 3 => 'e', 4 => 'hben', 5 => 'm', 6 => 'hbenm'];

    public static function at(object $row, string $target): int
    {
        return $target === 'T4' ? $row->c1_ms : $row->published_ms;
    }

    public function extract(object $row, string $target): array
    {
        $at = self::at($row, $target);
        $snapshot = app(Intake::class)->snapshot($row->event_id, $at);
        $pre = json_decode($row->features, true, flags: JSON_THROW_ON_ERROR);
        $updated = $target === 'T4' ? json_decode($row->update_features ?? '[]', true, flags: JSON_THROW_ON_ERROR) : [];
        $expected = $target === 'T4' ? $row->update_hash : $row->initial_hash;
        $payload = $target === 'T4' ? [$snapshot, $updated] : [$snapshot, $pre, $at];
        if ($expected !== null && $expected !== ComparisonDigest::hash($payload)) {
            throw new \UnexpectedValueException('News snapshot changed before feature extraction');
        }

        return self::sparse($snapshot ?? [], $pre, $updated, $at);
    }

    public static function sparse(array $article, array $market, array $updated, int $at): array
    {
        $terms = ['x:exposure' => (float) $market['exposure']];
        unset($market['exposure']);
        $language = $article['language'] ?? 'und';
        foreach (['title' => 'h', 'body' => 'b'] as $key => $group) {
            $words = preg_split('/[^\pL\pN]+/u', mb_strtolower(mb_substr($article[$key] ?? '', 0, 32768)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $terms['n:length_'.$group] = log1p(count($words));
            foreach (array_slice($words, 0, $group === 'h' ? 96 : 1000) as $i => $word) {
                $phrase = '';
                for ($j = $i; $j >= max(0, $i - 2); $j--) {
                    $phrase = mb_substr($words[$j], 0, 48).($phrase === '' ? '' : ' '.$phrase);
                    $token = "$group:$language:$phrase";
                    $terms[$token] = ($terms[$token] ?? 0) + 1;
                }
            }
        }
        foreach (['assets', 'entities'] as $family) {
            $terms['n:count_'.$family] = count($article[$family] ?? []);
            foreach ($article[$family] ?? [] as $id) {
                $terms['e:'.$family.':'.mb_strtolower($id)] = 1;
            }
        }
        $date = intdiv($at, 1000);
        foreach (['hour' => (int) gmdate('G', $date) / 24, 'day' => (int) gmdate('w', $date) / 7, 'month' => ((int) gmdate('n', $date) - 1) / 12] as $period => $ratio) {
            $terms["n:$period.sin"] = sin(2 * M_PI * $ratio);
            $terms["n:$period.cos"] = cos(2 * M_PI * $ratio);
        }
        foreach (['m' => $market, 'n' => $article['numeric'] ?? [], 'u' => $updated] as $group => $values) {
            foreach ($values as $key => $value) {
                if (! is_numeric($value) || ! is_finite((float) $value)) {
                    continue;
                }
                $v = (float) $value;
                $terms["$group:$key"] = preg_match('/amount|quantity|count|volume/i', $key) ? ($v < 0 ? -1 : 1) * log1p(abs($v)) : $v;
            }
        }

        return $terms;
    }

    public static function supports(array $terms, int $set): bool
    {
        return match ($set) {
            1,4,6 => ($terms['n:length_h'] ?? 0) > 0,
            2 => ($terms['n:length_h'] ?? 0) > 0 && ($terms['n:length_b'] ?? 0) > 0,
            3 => ($terms['n:count_assets'] ?? 0) + ($terms['n:count_entities'] ?? 0) > 0,
            5 => true,
        };
    }

    /** @param iterable<array<string,float|int>> $records */
    public static function fit(iterable $records, int $set, int $dimensions): array
    {
        $n = 0;
        $freq = $num = [];
        $groups = self::GROUPS[$set].'xu';
        foreach ($records as $terms) {
            if (! self::supports($terms, $set)) {
                continue;
            }
            $n++;
            foreach ($terms as $key => $value) {
                $kind = $key[0];
                if (! str_contains($groups, $kind)) {
                    continue;
                }
                if (in_array($kind, ['h', 'e', 'b'], true)) {
                    if (isset($freq[$kind][$key]) || count($freq[$kind] ?? []) < max(16384, 8 * $dimensions)) {
                        $freq[$kind][$key] = ($freq[$kind][$key] ?? 0) + 1;
                    }
                } else {
                    $num[$key][] = (float) $value;
                }
            }
        }
        ksort($num);
        $scale = $idf = [];
        foreach ($num as $key => $values) {
            sort($values, SORT_NUMERIC);
            $k = count($values) - 1;
            $iqr = $values[(int) ceil(.75 * $k)] - $values[(int) floor(.25 * $k)];
            $scale[$key] = [$values[intdiv($k, 2)], $iqr > 1e-12 ? $iqr : 1];
        }
        $budget = $dimensions - count($scale) * 2;
        if ($budget < 0) {
            throw new \OverflowException('Insufficient numeric feature budget');
        }
        $remaining = count($freq);
        foreach (['e' => 1500, 'h' => 2000, 'b' => 5000] as $kind => $limit) {
            if (! isset($freq[$kind])) {
                continue;
            }
            $words = $freq[$kind];
            ksort($words);
            arsort($words, SORT_NUMERIC);
            $quota = min($limit, intdiv($budget, $remaining--));
            foreach ($words as $word => $documents) {
                if ($quota <= 0) {
                    break;
                }
                if ($kind !== 'e' && ($documents < 2 || $documents === $n)) {
                    continue;
                }
                $idf[$word] = log(($n + 1) / ($documents + 1)) + 1;
                $quota--;
                $budget--;
            }
        }

        return ['version' => self::VERSION, 'set' => $set, 'rows' => $n, 'scale' => $scale, 'idf' => $idf,
            'dimensions' => count($scale) * 2 + count($idf)];
    }

    public static function vector(array $transform, array $terms): array
    {
        if ($transform['version'] !== self::VERSION) {
            throw new \RuntimeException('Incompatible news vocabulary');
        }
        $vector = [];
        foreach ($transform['scale'] as $key => [$median,$iqr]) {
            $vector[] = isset($terms[$key]) ? max(-10., min(10., ($terms[$key] - $median) / $iqr)) : 0.;
            $vector[] = isset($terms[$key]) ? 1. : 0.;
        }
        $norm = 0.;
        $offset = count($vector);
        foreach ($transform['idf'] as $key => $idf) {
            $v = isset($terms[$key]) ? (1 + log($terms[$key])) * $idf : 0.;
            $norm += $v * $v;
            $vector[] = $v;
        }
        if ($norm > 0) {
            $norm = sqrt($norm);
            for ($i = $offset; $i < count($vector); $i++) {
                $vector[$i] /= $norm;
            }
        }

        return $vector;
    }
}
