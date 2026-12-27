<?php

namespace App\Domain\News;

use App\Domain\Operations\MachineResources;
use App\Domain\Operations\PlatformMetrics;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Throwable;

final class NewsMetrics
{
    private static array $pending = [];

    private static bool $writing = false;

    public static function watch(): void
    {
        if (! config('news.baseline') && config('news.mode') === 'off') {
            return;
        }
        Event::listen(QueryExecuted::class, static function (QueryExecuted $e) {
            if (! self::$writing) {
                self::$pending['sql'] = (self::$pending['sql'] ?? 0) + 1;
                self::$pending['sql_ms'] = (self::$pending['sql_ms'] ?? 0) + $e->time;
            }
        });
        Event::listen(RequestHandled::class, static function (RequestHandled $e) {
            self::hit($e->response->getStatusCode() >= 500 ? 'http_5xx' : 'http');
        });
        Event::listen(JobAttempted::class, static function (JobAttempted $e) {
            self::hit($e->exception ? 'job_error' : 'job');
            self::flush();
        });
        app()->terminating(self::flush(...));
    }

    public static function hit(string $name): void
    {
        if (! config('news.baseline') && config('news.mode') === 'off') {
            return;
        }
        self::$pending[$name] = (self::$pending[$name] ?? 0) + 1;
    }

    public static function flush(): void
    {
        $at = intdiv(now()->timestamp, 60);
        $pending = self::$pending;
        self::$pending = [];
        self::$writing = true;
        try {
            foreach ($pending as $name => $count) {
                $key = "news:metrics:$at:$name";
                Cache::add($key, 0, 7200);
                Cache::increment($key, (int) round($count));
            }
        } catch (Throwable) {
            // Metrics must never stop an original job or request.
        } finally {
            self::$writing = false;
        }
    }

    public static function sample(): array
    {
        $minute = intdiv(now()->timestamp, 60) - 1;
        $names = ['sql', 'sql_ms', 'http', 'http_5xx', 'job', 'job_error', 'provider', 'news_exchange', 'news_http', 'signal_check'];
        $values = Cache::many(array_map(fn ($k) => "news:metrics:$minute:$k", $names));
        $data = array_combine($names, array_map('intval', array_values($values)));
        $resources = MachineResources::sample();
        $data += array_intersect_key($resources, array_flip(['available', 'load', 'pressure']));
        if (config('platform.distributed')) {
            foreach (app(PlatformMetrics::class)->summary() as $name => $row) {
                $data[$name.'_p95_ms'] = (int) $row['p95'];
            }
        }
        $data['disk_free_mb'] = (int) (disk_free_space(storage_path()) / 1048576);
        $data['workers'] = WorkerMetrics::collect($minute);
        $data['dirty'] = DB::table('news_dirty')->count();
        $data['late'] = DB::table('news_windows')->where('due_ms', '<', now()->subMinutes(5)->getTimestampMs())->count();
        $data['mode'] = config('news.mode');
        self::store('minute', $minute, $data);
        foreach ([15, 60, 1440] as $n) {
            if (($minute + 1) % $n !== 0) {
                continue;
            }
            self::store('rollup_'.$n, $minute, self::summary($minute - $n + 1, $minute));
        }
        if (($minute + 1) % 1440 === 0 && in_array($data['mode'], ['shadow', 'paper', 'live'], true)) {
            $same = DB::table('news_metrics')->where('scope', 'minute')->whereBetween('bucket', [$minute - 1439, $minute])
                ->where('data->mode', $data['mode'])->count();
            if ($same >= 1368) {
                self::store('phase_'.$data['mode'], intdiv($minute, 1440), ['minutes' => $same]);
            }
        }
        if ($minute % 60 === 0) {
            foreach (['minute' => 3, 'rollup_15' => 30, 'rollup_60' => 90, 'rollup_1440' => 365] as $scope => $days) {
                DB::table('news_metrics')->where('scope', $scope)->where('bucket', '<', $minute - $days * 1440)->delete();
            }
            DB::table('news_deliveries')->where('expires_at_ms', '<', now()->subDays(90)->getTimestampMs())->delete();
            DB::table('news_deliveries')->where('expires_at_ms', '<', now()->getTimestampMs())->whereNotNull('reply')->update(['reply' => null]);
            DB::table('news_inputs')->where('updated_at', '<', now()->subDays(14))->delete();
            DB::table('news_profiles')->where('created_at', '<', now()->subDays(90))->delete();
        }

        return $data;
    }

    public static function store(string $scope, int $bucket, array $data): void
    {
        DB::table('news_metrics')->upsert([compact('scope', 'bucket') + ['data' => json_encode($data, JSON_THROW_ON_ERROR)]], ['scope', 'bucket']);
    }

    public static function firstMinute(): int
    {
        $since = config('news.baseline_since');

        return $since !== null && config('news.mode') === 'off' ? intdiv($since, 60) + 1 : 0;
    }

    public static function status(): array
    {
        $latest = DB::table('news_metrics')->where('scope', 'minute')->where('bucket', '>=', self::firstMinute())->latest('bucket')->first();
        $data = json_decode($latest->data ?? '{}', true, flags: JSON_THROW_ON_ERROR);

        return [
            'baseline' => config('news.baseline'), 'since' => config('news.baseline_since'), 'mode' => config('news.mode'),
            'sampled_at' => $latest ? (int) $latest->bucket * 60 : null, 'workers' => $data['workers'] ?? [],
        ];
    }

    private static function statistics(array $items): array
    {
        sort($items, SORT_NUMERIC);
        $count = count($items);

        return ['avg' => round(array_sum($items) / $count, 3), 'p95' => $items[(int) ceil(.95 * $count) - 1],
            'max' => $items[$count - 1], 'min' => $items[0], 'samples' => $count];
    }

    public static function summary(int $start, int $end): array
    {
        $values = [];
        $workers = [];
        $series = [];
        $n = 0;
        foreach (DB::table('news_metrics')->where('scope', 'minute')->whereBetween('bucket', [$start, $end])->cursor() as $row) {
            $n++;
            $data = json_decode($row->data, true, flags: JSON_THROW_ON_ERROR);
            foreach ($data as $name => $value) {
                if (is_numeric($value)) {
                    $values[$name][] = $value;
                }
            }
            foreach ($data['workers'] ?? [] as $host => $sample) {
                $workers[$host] ??= ['minutes' => 0, 'missing_minutes' => 0];
                if (! isset($sample['cpu_pct']) && ! isset($sample['memory_pct']) && ! isset($sample['disk_pct'])) {
                    $workers[$host]['missing_minutes']++;

                    continue;
                }
                $workers[$host]['minutes']++;
                foreach ($sample as $name => $value) {
                    if (is_numeric($value)) {
                        $series[$host][$name][] = $value;
                    }
                }
            }
        }
        foreach ($workers as $host => $counts) {
            $workers[$host]['coverage_pct'] = round(100 * $counts['minutes'] / ($counts['minutes'] + $counts['missing_minutes']), 2);
            $workers[$host] += array_map(self::statistics(...), $series[$host] ?? []);
        }

        return ['minutes' => $n, 'workers' => $workers] + array_map(self::statistics(...), $values);
    }
}
