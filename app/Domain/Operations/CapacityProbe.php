<?php

namespace App\Domain\Operations;

use RuntimeException;
use Symfony\Component\Process\Process;
use Trademinator\Indicators\Indicators;

final class CapacityProbe
{
    public const VERSION = 2;

    // Fixed reference milliseconds per unit and percentage weight.
    public const REFERENCE = [
        'float' => [3.7, 15], 'decimal' => [3.6, 10], 'distance' => [4.6, 15], 'matrix' => [4.0, 15],
        'sort' => [3.0, 10], 'statistics' => [3.0, 10], 'array' => [3.0, 10], 'indicator' => [3.0, 15],
    ];

    // Process CPU time isolates arithmetic from run-queue waits. The
    // concurrent throughput test below deliberately uses elapsed time.
    private static function cpuMs(): float
    {
        $r = getrusage();

        return ($r['ru_utime.tv_sec'] + $r['ru_stime.tv_sec']) * 1000
            + ($r['ru_utime.tv_usec'] + $r['ru_stime.tv_usec']) / 1000;
    }

    public static function unit(): array
    {
        $a = range(1, 128);
        $b = array_reverse($a);
        $series = [];
        for ($i = 0; $i < 512; $i++) {
            $series[] = ['close' => (string) (100 + $i % 37)];
        }
        $indicators = new Indicators;
        $inputs = [];
        for ($i = 0; $i < 2048; $i++) {
            $inputs[] = ($i * 379) % 2048;
        }
        $sum = 0.;
        $times = [];
        foreach (self::REFERENCE as $name => $_) {
            $start = self::cpuMs();
            switch ($name) {
                case 'float':
                    for ($i = 1; $i <= 100000; $i++) {
                        $sum += sqrt($i) * log($i + 1);
                    }
                    break;
                case 'decimal':
                    $v = '1';
                    for ($i = 0; $i < 20000; $i++) {
                        $v = bcmul($v, '1.00000001', 24);
                    }
                    break;
                case 'distance':
                    for ($i = 0; $i < 2000; $i++) {
                        $d = 0.;
                        for ($j = 0; $j < 128; $j++) {
                            $d += ($a[$j] - $b[$j]) ** 2;
                        }
                        $sum += sqrt($d);
                    }
                    break;
                case 'matrix':
                    $mat = array_chunk($a, 8);
                    for ($k = 0; $k < 80; $k++) {
                        foreach ($mat as $x) {
                            foreach ($mat as $y) {
                                $dot = 0.;
                                for ($j = 0; $j < 8; $j++) {
                                    $dot += $x[$j] * $y[$j];
                                }
                                $sum += $dot;
                            }
                        }
                    }
                    break;
                case 'sort':
                    for ($i = 0; $i < 16; $i++) {
                        $copy = $inputs;
                        sort($copy, SORT_NUMERIC);
                    }
                    break;
                case 'statistics':
                    for ($i = 0; $i < 90; $i++) {
                        $mean = array_sum($inputs) / count($inputs);
                        foreach ($inputs as $v) {
                            $sum += ($v - $mean) * ($v - $mean);
                        }
                    }
                    break;
                case 'array':
                    for ($i = 0; $i < 85; $i++) {
                        $map = [];
                        foreach ($inputs as $v) {
                            $map[$v] = $v + 1;
                        }
                    }
                    break;
                case 'indicator':
                    for ($i = 0; $i < 4; $i++) {
                        $indicators->sma($series, 20);
                    }
                    break;
            }
            $times[$name] = self::cpuMs() - $start;
        }

        return $times;
    }

    public static function median(array $values): float
    {
        sort($values, SORT_NUMERIC);

        return $values[intdiv(count($values), 2)];
    }

    public static function evaluate(array $samples): array
    {
        $speed = 0.;
        $noise = 0.;
        $times = [];
        foreach (self::REFERENCE as $key => [$target,$weight]) {
            $values = array_column($samples, $key);
            if (count($values) < 3 || min($values) <= 0 || ! is_finite(max($values))) {
                throw new RuntimeException('Invalid benchmark sample.');
            }
            $median = self::median($values);
            $times[$key] = round($median, 4);
            $noise = max($noise, self::median(array_map(fn ($x) => abs($x - $median), $values)) / $median);
            $speed += log($target / $median) * $weight / 100;
        }
        if ($noise > .20) {
            throw new RuntimeException('Unstable benchmark. Retaining previous capacity.');
        }

        return ['speed' => round(max(.1, min(8, exp($speed))), 4), 'noise' => round($noise, 4), 'milliseconds' => $times];
    }

    public static function run(int $rounds): array
    {
        self::unit();
        $samples = [];
        for ($i = 0; $i < $rounds; $i++) {
            $samples[] = self::unit();
        }

        return self::evaluate($samples);
    }

    // Bounded independent CLI children. Measure only overlapping work, excluding PHP startup.
    public static function parallel(int $width, float $unitMs): float
    {
        $workers = [];
        try {
            $code = <<<'CHILD'
require 'vendor/autoload.php';
use App\Domain\Operations\CapacityProbe;
CapacityProbe::unit();
$ticks = [hrtime(true)];
do {
    CapacityProbe::unit();
    $ticks[] = hrtime(true);
} while (end($ticks) - $ticks[0] < 900000000);
echo json_encode($ticks);
CHILD;
            for ($i = 0; $i < $width; $i++) {
                $ini = php_ini_loaded_file() ? ['-c', php_ini_loaded_file()] : [];
                $p = new Process([PHP_BINARY, ...$ini, '-d', 'memory_limit=96M', '-r', $code], base_path(), timeout: 12);
                $workers[] = $p;
                $p->start();
            }
            $rates = [];
            foreach ($workers as $p) {
                $p->wait();
                if (! $p->isSuccessful()) {
                    throw new RuntimeException('Parallel measurement failed.');
                }
                $rates[] = json_decode($p->getOutput(), true, flags: JSON_THROW_ON_ERROR);
            }
            // Integrate fractional completions over the same three windows
            // for every child. Time spent descheduled counts against throughput.
            $start = max(array_column($rates, 0));
            $end = min(array_map(fn ($ticks) => end($ticks), $rates));
            $window = ($end - $start) / 3;
            if ($window < 150000000) {
                throw new RuntimeException('Insufficient overlap between parallel samples.');
            }
            $totals = [];
            for ($n = 0; $n < 3; $n++) {
                $left = $start + $n * $window;
                $right = $left + $window;
                $units = 0.;
                foreach ($rates as $ticks) {
                    for ($i = 1; $i < count($ticks); $i++) {
                        $duration = $ticks[$i] - $ticks[$i - 1];
                        $units += max(0, min($right, $ticks[$i]) - max($left, $ticks[$i - 1])) / $duration;
                    }
                }
                $totals[] = $units * $unitMs * 1e6 / $window;
            }
            $median = self::median($totals);
            if ($median <= 0 || self::median(array_map(fn ($x) => abs($x - $median), $totals)) > .25 * $median) {
                throw new RuntimeException('Unstable parallel throughput.');
            }

            return round($median, 4);
        } finally {
            foreach ($workers as $p) {
                if ($p->isRunning()) {
                    $p->stop(0);
                }
            }
        }
    }
}
