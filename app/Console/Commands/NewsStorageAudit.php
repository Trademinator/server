<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class NewsStorageAudit extends Command
{
    protected $signature = 'trademinator:storage-audit {--limit=1000}';

    protected $description = 'Read-only table sizes, disk headroom and bounded orphan checks';

    public function handle(): int
    {
        $tables = [];
        foreach (Schema::getTables() as $row) {
            $tables[$row['name']] = $row['size'] ?? null;
        }
        arsort($tables);
        $orphans = [];
        $limit = max(1, min(10000, (int) $this->option('limit')));
        foreach ([['articles', 'event_id', 'events'], ['observations', 'event_id', 'events'], ['predictions', 'observation_id', 'observations'], ['candidates', 'run_id', 'tournaments']] as [$table,$key,$parent]) {
            if (! array_key_exists('news_'.$table, $tables)) {
                continue;
            }
            $sample = DB::table('news_'.$table)->whereNotNull($key)->latest('id')->limit($limit)->select($key);
            $orphans[$table] = DB::query()->fromSub($sample, 's')->leftJoin('news_'.$parent.' as p', 'p.id', '=', 's.'.$key)->whereNull('p.id')->count();
        }
        $this->line(json_encode(['free_bytes' => disk_free_space(storage_path()), 'table_bytes' => $tables, 'recent_orphans' => $orphans, 'sample_limit' => $limit], JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
