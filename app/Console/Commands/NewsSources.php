<?php

namespace App\Console\Commands;

use App\Domain\News\Intake;
use App\Domain\News\IntakeCollect;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class NewsSources extends Command
{
    protected $signature = 'trademinator:news-sources {action=discover : discover, verify, add, enable, disable, status}
        {--id=} {--url=} {--kind=root} {--family=publication} {--trusted} {--group=easy} {--asset=*}';

    protected $description = 'Discover News Intelligence endpoints or change a publisher configuration';

    public function handle(IntakeCollect $collector, Intake $intake): int
    {
        $action = $this->argument('action');
        if ($action === 'discover') {
            if (config('news.mode', 'off') !== 'off') {
                $collector->discover();
            }

            return self::SUCCESS;
        }
        $query = DB::table('news_endpoints');
        if ($id = $this->option('id')) {
            $query->where('id', $id);
        }
        if ($action === 'status') {
            $rows = $query->orderByDesc('failures')->limit(100)->get(['id', 'kind', 'family', 'trusted', 'enabled', 'status', 'failures', 'url']);
            $this->table(['ID', 'Kind', 'Family', 'Trusted', 'Enabled', 'Status', 'Failures', 'URL'], $rows->map(fn ($r) => (array) $r)->all());

            return self::SUCCESS;
        }
        if ($action === 'verify') {
            $query->where('enabled', true)->whereNotIn('kind', ['archive', 'article'])->update(['next_ms' => 0]);
            $collector->dispatch('live');

            return self::SUCCESS;
        }
        if ($id && in_array($action, ['enable', 'disable'], true)) {
            $query->update(['enabled' => $action === 'enable', 'next_ms' => 0]);

            return self::SUCCESS;
        }
        $kind = $this->option('kind');
        $family = $this->option('family');
        if ($action !== 'add' || ! $this->option('url') || ! in_array($kind, ['root', 'feed', 'archive', 'listing', 'article'], true)
            || ! in_array($this->option('group'), ['easy', 'difficult', 'ambiguous'], true)
            || ! in_array($family, ['project', 'exchange', 'publication', 'coingecko', 'negative'], true)) {
            return self::INVALID;
        }
        $state = ['negative_group' => $this->option('group'), 'assets' => $this->option('asset')];
        $id = $intake->register($this->option('url'), $family, $this->option('trusted'), $kind, $state, $kind === 'archive');
        DB::table('news_endpoints')->where('id', $id)->update(['family' => $family, 'trusted' => $this->option('trusted'), 'state' => json_encode($state, JSON_THROW_ON_ERROR), 'enabled' => true, 'next_ms' => 0]);
        $this->info('Source '.$id);

        return self::SUCCESS;
    }
}
