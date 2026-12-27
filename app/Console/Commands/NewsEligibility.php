<?php

namespace App\Console\Commands;

use App\Domain\News\NewsWindows;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class NewsEligibility extends Command
{
    protected $signature = 'trademinator:news-eligibility {operation=status} {--limit=}';

    protected $description = 'Check event isolation before acquiring any exchange candles';

    public function handle(NewsWindows $windows): int
    {
        $limit = max(1, min(1000, (int) ($this->option('limit') ?: config('news.batch'))));
        $op = $this->argument('operation');
        if ($op === 'rebuild') {
            DB::table('news_events')->select('id', 'published_ms')->chunkById($limit, function ($batch) {
                $rows = $batch->map(fn ($r) => ['event_id' => $r->id, 'priority' => $r->published_ms, 'token' => (string) Str::uuid()])->all();
                DB::table('news_dirty')->upsert($rows, ['event_id']);
                DB::table('news_windows')->whereIn('event_id', $batch->pluck('id'))->where('mask', '>', 0)->update(['due_ms' => now()->getTimestampMs(), 'cursor' => null]);
            });
        } elseif ($op === 'analyze') {
            if (config('news.mode') !== 'off' && DB::table('news_dirty')->exists()) {
                $this->info((string) $windows->analyze(NewsWindows::catalogue(), $limit));
            }

            return self::SUCCESS;
        } elseif (! in_array($op, ['status', 'report', 'coverage', 'rejected', 'estimate'], true)) {
            return self::INVALID;
        }
        $this->line(json_encode(['pending' => DB::table('news_dirty')->count(), 'coverage' => DB::table('news_events')->where('active', true)->groupBy('coverage')->selectRaw('coverage,count(*) as n')->get(),
            'windows' => DB::table('news_windows')->when($op === 'rejected', fn ($q) => $q->where('mask', 0))->groupBy('step_ms', 'reason')->selectRaw('step_ms,reason,count(*) as n')->get()], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
