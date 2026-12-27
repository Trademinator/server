<?php

namespace App\Console\Commands;

use App\Domain\News\IntakeCollect;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class NewsCollect extends Command
{
    protected $signature = 'trademinator:news-collect {action=live : live, history, pause, resume, status}';

    protected $description = 'Dispatch due News Intelligence source checks or manage the archive backlog';

    public function handle(IntakeCollect $collector): int
    {
        $action = $this->argument('action');
        if (in_array($action, ['pause', 'resume'], true)) {
            DB::table('news_intake_state')->where('key', 'paused')->update(['value' => $action === 'pause' ? '1' : '0']);
        } elseif ($action === 'status') {
            $rows = DB::table('news_endpoints')->selectRaw('kind,status,history,enabled,count(*) as total')->groupBy('kind', 'status', 'history', 'enabled')->get();
            $this->table(['Kind', 'Status', 'Backfill', 'Enabled', 'Count'], $rows->map(fn ($r) => (array) $r)->all());
        } elseif (in_array($action, ['live', 'history'], true)) {
            if (config('news.mode', 'off') === 'off') {
                return self::SUCCESS;
            }
            if (! DB::table('news_endpoints')->exists()) {
                $collector->discover();
            }
            $this->info('Queued '.$collector->dispatch($action).' source checks');
        } else {
            return self::INVALID;
        }

        return self::SUCCESS;
    }
}
