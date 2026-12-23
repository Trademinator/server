<?php

namespace App\Domain\Features;

use Trademinator\Indicators\Indicators;

/** Each routine receives its own untouched, timestamp-indexed series. */
final class IndicatorBenchmark
{
    public function run(int $count): array
    {
        $series = [];
        for ($i = 0; $i < $count; $i++) {
            $ms = 1700000000000 + $i * 60000;
            $p = 100 + ($i * 17) % 23;
            $series[$ms] = ['microtimestamp' => $ms, 'timestamp' => intdiv($ms, 1000), 'open' => (string) $p, 'high' => (string) ($p + 3), 'low' => (string) ($p - 3), 'close' => $p.'.'.($i % 7), 'volume' => (string) ($i + 1)];
        }
        $calculator = new Indicators;
        $result = [];
        foreach (['normalize', 'ema', 'smma', 'sma', 'tp', 'tr', 'min_max', 'chop', 'percentage', 'difference', 'numeric_or', 'consecutive', 'delayed', 'ichimoku', 'sto', 'sto_rsi', 'compare', 'slope', 'inflexion', 'md', 'cci', 'dm', 'gain', 'rsi', 'roc', 'macd', 'ppo', 'atr', 'atrp', 'adx', 'midkey', 'ao', 'ac', 'bb', 'keltner', 'squeeze', 'super_trend', 'price_speed', 'volume_activity', 'candle_geometry', 'candle_anatomy'] as $metric) {
            $rows = $series;
            $args = match ($metric) {
                'md' => [20, 'close', 'open'],
                'inflexion' => ['close', 'open'],
                default => [],
            };
            $start = hrtime(true);
            $keys = $calculator->$metric($rows, ...$args);
            $result[$metric] = ['ms' => (hrtime(true) - $start) / 1e6, 'sha256' => hash('sha256', serialize([$keys, $rows]))];
            unset($rows);
        }

        return $result;
    }
}
