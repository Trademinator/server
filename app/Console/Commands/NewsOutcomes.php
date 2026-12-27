<?php

namespace App\Console\Commands;

use App\Domain\News\NewsPlanner;
use App\Domain\News\NewsWindows;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class NewsOutcomes extends Command
{
    protected $signature = 'trademinator:news-outcomes {operation=status} {--limit=}';

    protected $description = 'Plan sparse event windows, retry unavailable observations and inspect label coverage';

    public function handle(NewsPlanner $planner): int
    {
        $op = $this->argument('operation');
        $limit = max(1, min(500, (int) ($this->option('limit') ?: config('news.batch'))));
        $due = DB::table('news_windows')->where('mask', '>', 0)->where('due_ms', '<=', now()->getTimestampMs());
        if (in_array($op, ['plan', 'acquire', 'calculate'], true)) {
            if (config('news.mode') === 'off' || (! $due->exists() && ! DB::table('news_gaps')->where('retry_ms', '<=', now()->getTimestampMs())->exists())) {
                return self::SUCCESS;
            }
            $this->info((string) $planner->plan(NewsWindows::catalogue(), $limit, $op === 'acquire'));
        } elseif ($op === 'retry') {
            $ids = DB::table('news_gaps')->orderByDesc('id')->limit($limit)->pluck('id');
            DB::table('news_gaps')->whereIn('id', $ids)->update(['attempts' => 0, 'retry_ms' => now()->getTimestampMs()]);
        } elseif ($op === 'verify') {
            $ids = DB::table('news_windows')->where('mask', '>', 0)->whereNull('due_ms')->orderBy('checked_at')->limit($limit)->pluck('id');
            DB::table('news_windows')->whereIn('id', $ids)->update(['due_ms' => now()->getTimestampMs(), 'checked_at' => now()]);
        } elseif (in_array($op, ['estimate', 'status', 'distribution', 'unavailable'], true)) {
            $data = ['due' => $due->count(), 'gaps' => DB::table('news_gaps')->groupBy('reason')->selectRaw('reason,count(*) as n')->get()];
            if ($op === 'estimate') {
                $count = 0;
                foreach (NewsWindows::catalogue() as $grid => $venues) {
                    [$step,$phase] = explode(':', $grid);
                    $n = DB::table('news_windows')->where(['step_ms' => $step, 'phase_ms' => $phase])->where('mask', '>', 0)->count();
                    foreach ($venues as $venue => $periods) {
                        $count += $n * count($periods) * DB::table('markets as m')->join('exchanges as e', 'm.exchange_id', '=', 'e.exchange_id')
                            ->where('e.class', $venue)->whereIn('m.market_id', DB::table('market_subscriptions')->where('active', true)->select('market_id'))->count();
                    }
                }
                $data += ['series_windows' => $count, 'maximum_bar_slots' => $count * 22];
            }
            if ($op === 'distribution') {
                foreach (['t1' => 1, 't2' => 2, 't3' => 4] as $k => $bit) {
                    $data[$k] = DB::table('news_observations')->whereRaw('(mask & ?) != 0', [$bit])->groupBy($k)->selectRaw("$k,count(*) as n")->get();
                }
            }
            $this->line(json_encode($data, JSON_THROW_ON_ERROR));
        } else {
            return self::INVALID;
        }

        return self::SUCCESS;
    }
}
