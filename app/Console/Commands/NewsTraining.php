<?php

namespace App\Console\Commands;

use App\Domain\News\NewsShadow;
use App\Domain\News\NewsTournament;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class NewsTraining extends Command
{
    protected $signature = 'trademinator:news-training {action=status : status, dispatch, capture or rollback} {--run= : Tournament ID for diagnostics or rollback}';

    protected $description = 'Run and inspect News Outcome tournaments and prospective predictions';

    public function handle(NewsTournament $tournament, NewsShadow $shadow): int
    {
        $action = $this->argument('action');
        $id = (int) $this->option('run');
        if ($action === 'status') {
            $runs = DB::table('news_tournaments')->when($id, fn ($q) => $q->where('id', $id))->latest('id')->limit(30)
                ->get(['id', 'market_id', 'period', 'target', 'cutoff_ms', 'status', 'leader', 'benchmark', 'reason', 'expires_ms']);
            $this->table(['ID', 'Market', 'Period', 'Target', 'Cutoff', 'State', 'Leader', 'Market only', 'Reason', 'Expires'], $runs->map(fn ($r) => (array) $r));
            if ($id) {
                $this->line(DB::table('news_tournaments')->where('id', $id)->value('report') ?? 'No confirmed results yet');
            }

            return self::SUCCESS;
        }
        if ($action === 'rollback') {
            return $id && $shadow->rollback($id) ? self::SUCCESS : self::FAILURE;
        }
        if (! in_array($action, ['capture', 'dispatch'], true)) {
            return self::INVALID;
        }
        if (NewsTournament::enabled()) {
            Cache::lock('news:training:'.$action, 300)->get(function () use ($action, $tournament, $shadow) {
                if ($action === 'dispatch') {
                    $tournament->dispatch();
                } else {
                    $shadow->capture();
                }
            });
        }

        return self::SUCCESS;
    }
}
