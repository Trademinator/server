<?php

namespace App\Domain\News;

use App\Domain\Research\SemanticLabels;

final class NewsMeasures
{
    public static function valid(array $bar): bool
    {
        if (isset($bar['reconstruction'])) {
            return false;
        }
        foreach (['open', 'high', 'low', 'close', 'volume'] as $key) {
            $v = (string) ($bar[$key] ?? '');
            if (! preg_match('/^\d{1,40}(?:\.\d{1,32})?$/D', $v) || ($key !== 'volume' && bccomp($v, '0', 32) <= 0)) {
                return false;
            }
        }
        foreach (['open', 'close'] as $key) {
            if (bccomp($bar[$key], $bar['high'], 32) > 0 || bccomp($bar[$key], $bar['low'], 32) < 0) {
                return false;
            }
        }

        return true;
    }

    private static function result(array $from, array $to, float $vol, int $h): array
    {
        $ratio = bcdiv((string) $to['close'], (string) $from['close'], 32);
        $change = bcsub($ratio, '1', 32);
        $m = tanh((log((float) $to['close']) - log((float) $from['close'])) / sqrt($h) / $vol);

        return ['return' => $change, 'm' => $m, 'label' => SemanticLabels::classify($m)];
    }

    // Keys are OPEN times. A bar belongs to the sample only after its own close.
    public static function calculate(object $window, array $bars, int $now): ?array
    {
        $base = $window->c0_ms;
        $step = $window->step_ms;
        $past = [];
        for ($i = 20; $i > 0; $i--) {
            $bar = $bars[$base - $step * $i] ?? [];
            if (! self::valid($bar)) {
                return null;
            }
            $past[] = $bar;
        }
        $zero = $past[19];
        $vol = (new SemanticLabels)->atr($past) / (float) $zero['close'];
        if (! is_finite($vol) || $vol <= 1e-12) {
            return null;
        }
        $mean = array_sum(array_column($past, 'volume')) / 20;
        $features = ['exposure' => ($base + $step - $window->published_ms) / $step, 'volatility' => $vol,
            'volume_ratio' => $mean > 0 ? $zero['volume'] / $mean : 0,
            'range' => ($zero['high'] - $zero['low']) / $zero['close'],
            'flat_ratio' => count(array_filter($past, fn ($b) => bccomp($b['high'], $b['low'], 32) === 0)) / 20];
        foreach ([1, 3, 5, 10, 19] as $span) {
            $features["trend_$span"] = log($zero['close'] / $past[19 - $span]['close']);
        }
        $c1 = $base + $step;
        $c2 = $c1 + $step;
        $first = $now >= $c1 && self::valid($bars[$base] ?? []) ? $bars[$base] : null;
        $second = $now >= $c2 && ($window->mask & 2) && self::valid($bars[$c1] ?? []) ? $bars[$c1] : null;
        $measures = ['v0' => $vol, 'close0' => $zero['close']];
        $update = null;
        if ($first) {
            $measures['t1'] = self::result($zero, $first, $vol, 1);
            $update = ['first_move' => $measures['t1']['m'], 'volume_ratio' => $mean > 0 ? $first['volume'] / $mean : 0,
                'range' => ($first['high'] - $first['low']) / $zero['close']];
        }
        if ($second) {
            $measures['t2'] = self::result($zero, $second, $vol, 2);
        }
        if ($first && $second) {
            $measures['t3'] = self::result($first, $second, $vol, 1);
        }

        return ['revision' => $window->revision, 'mask' => $window->mask, 'published_ms' => $window->published_ms, 'c0_ms' => $base, 'c1_ms' => $c1, 'c2_ms' => $c2,
            'features' => json_encode($features, JSON_THROW_ON_ERROR), 'update_features' => $update ? json_encode($update, JSON_THROW_ON_ERROR) : null,
            'measurements' => json_encode($measures, JSON_THROW_ON_ERROR), 't1' => $measures['t1']['label'] ?? null, 't2' => $measures['t2']['label'] ?? null, 't3' => $measures['t3']['label'] ?? null,
            'available1_ms' => $first ? $c1 : null, 'available2_ms' => $second ? $c2 : null,
            'version' => hash('sha256', json_encode([SemanticLabels::VERSION, $window->revision, $base, $features, $update, $measures], JSON_THROW_ON_ERROR))];
    }
}
