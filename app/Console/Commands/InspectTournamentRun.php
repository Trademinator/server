<?php

namespace App\Console\Commands;

use App\Domain\Intelligence\DistributedTournament;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class InspectTournamentRun extends Command
{
    protected $signature = 'trademinator:tournament-run {run : Immutable run UUID}
        {--report : Include the full saved result, if available}
        {--steps : Include up to 100 durable step summaries and attempts}
        {--step-page=1 : Step details page}';

    protected $description = 'Read and verify a saved tournament attempt and its immutable manifest';

    public function handle(): int
    {
        try {
            $id = (string) $this->argument('run');
            if (! Str::isUuid($id)) {
                throw new RuntimeException('Invalid tournament run UUID.');
            }
            $columns = ['run_id', 'dataset_id', 'market_key', 'cohort_sha256', 'status', 'manifest_sha256',
                'manifest', 'report_sha256', 'failure', 'created_at', 'finished_at'];
            if ($this->option('report')) {
                $columns[] = 'report';
            }
            $row = DB::table('intelligence_tournament_runs')->where('run_id', $id)->first($columns);
            if ($row === null || ! hash_equals($row->manifest_sha256, hash('sha256', $row->manifest))) {
                throw new RuntimeException('Tournament run missing or manifest checksum mismatch.');
            }
            $result = (array) $row;
            $result['manifest'] = json_decode($row->manifest, true, flags: JSON_THROW_ON_ERROR);
            $page = filter_var($this->option('step-page'), FILTER_VALIDATE_INT);
            if ($page === false || $page < 1 || $page > 10000) {
                throw new RuntimeException('Invalid step page.');
            }
            $progress = app(DistributedTournament::class)->progress($id, (bool) $this->option('steps'), $page);
            if ($progress !== null) {
                $result['distributed_progress'] = $progress;
            }
            if ($this->option('report') && $row->report !== null) {
                if (! is_string($row->report_sha256) || ! hash_equals($row->report_sha256, hash('sha256', $row->report))) {
                    throw new RuntimeException('Tournament run report checksum mismatch.');
                }
                $result['report'] = json_decode($row->report, true, flags: JSON_THROW_ON_ERROR);
            }
            $this->line(json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }
}
