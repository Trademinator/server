<?php

namespace App\Domain\News;

use Illuminate\Support\Facades\DB;

final class NewsReadiness
{
    public function report(): array
    {
        $now = now()->getTimestampMs();
        $mode = config('news.mode');
        $baseline = DB::table('news_metrics')->where('scope', 'baseline')->latest('bucket')->first();
        $latest = DB::table('news_metrics')->where('scope', 'minute')->latest('bucket')->first();
        $reference = json_decode($baseline->data ?? '{}', true);
        $metrics = json_decode($latest->data ?? '{}', true);
        $warnings = [];
        if (! $baseline) {
            $warnings[] = 'No frozen baseline';
        }
        if (! $latest || $latest->bucket < intdiv($now, 60000) - 5) {
            $warnings[] = 'Missing recent telemetry';
        }
        $channels = DB::table('news_endpoints')->where('enabled', true)->whereIn('kind', ['gdelt', 'feed', 'listing'])->groupBy('status')
            ->selectRaw('status,count(*) as n')->pluck('n', 'status');
        if (! ($channels['operational'] ?? 0)) {
            $warnings[] = 'No operational feed';
        }
        $gdelt = DB::table('news_endpoints')->where('kind', 'gdelt')->where('enabled', true)->where('status', 'operational')->max('updated_at');
        if (config('gdelt.enabled') && (! $gdelt || strtotime($gdelt) < now()->timestamp - 86400)) {
            $warnings[] = 'GDELT is missing or stale';
        }
        $profiles = DB::table('news_profiles')->where('passed', true)->where('created_at', '>=', now()->subDays(30))->distinct()->count('node');
        if (! $profiles) {
            $warnings[] = 'No recent worker profile';
        }
        $models = DB::table('news_tournaments')->where('status', 'active')->where('expires_ms', '>', $now)->count();
        if (! $models) {
            $warnings[] = 'No promoted model';
        }
        foreach (['api_p95_ms', 'wait.signals_p95_ms', 'wait.commercial_p95_ms', 'http_5xx'] as $k) {
            if (isset($metrics[$k],$reference[$k]) && $metrics[$k] > max(1, $reference[$k]['p95'] * 1.5)) {
                $warnings[] = "Elevated $k";
            }
        }
        $deliveries = DB::table('news_deliveries')->where('expires_at_ms', '>', $now - 86400000)
            ->selectRaw('count(*) as sent, sum(case when acked then 1 else 0 end) as acknowledged,sum(case when cancelled then 1 else 0 end) as cancelled,count(fingerprint) as checked')->first();
        $funnel = ['articles' => DB::table('news_articles')->where('published_ms', '>=', $now - 86400000)->count(),
            'events' => DB::table('news_events')->where('active', true)->where('published_ms', '>=', $now - 86400000)->count(),
            'isolated' => DB::table('news_windows')->where('published_ms', '>=', $now - 86400000)->where('mask', '>', 0)->count(),
            'qualified' => DB::table('news_predictions')->where('valid', true)->where('qualified', true)->where('predicted_ms', '>=', $now - 86400000)->count()];
        $trials = [];
        foreach (['shadow' => 7, 'paper' => 30, 'live' => 90] as $phase => $days) {
            $seen = DB::table('news_metrics')->where('scope', 'phase_'.$phase)->where('bucket', '>=', intdiv($now, 86400000) - $days)->where('bucket', '<', intdiv($now, 86400000))->count();
            $trials[$phase] = ['observed_days' => $seen, 'target_days' => $days];
        }

        return ['mode' => $mode, 'pilots' => count(config('news.pilots')), 'profiles' => $profiles, 'models' => $models, 'feeds' => $channels,
            'baseline_minutes' => $reference['minutes'] ?? 0, 'last_minute' => $metrics, 'funnel' => $funnel, 'delivery' => $deliveries, 'trials' => $trials, 'warnings' => $warnings];
    }
}
