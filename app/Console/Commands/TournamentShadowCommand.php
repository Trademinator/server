<?php

namespace App\Console\Commands;

use App\Domain\Intelligence\DistributedTournament;
use App\Domain\Intelligence\TournamentDispatchCandidates;
use App\Jobs\PublishTournamentShadow;
use App\Jobs\RunTournamentShadow;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

final class TournamentShadowCommand extends Command
{
    protected $signature = 'trademinator:shadow {mode : publish|predict|score}
        {--dataset= : Tournament dataset UUID}
        {--limit=4 : Maximum legacy publication dispatches per invocation}';

    protected $description = 'Research-only queued challenger publication, candle prediction and delayed scoring';

    public function handle(TournamentDispatchCandidates $candidates, DistributedTournament $tournaments): int
    {
        try {
            $mode = (string) $this->argument('mode');
            $dataset = $this->option('dataset');
            if (! in_array($mode, ['publish', 'predict', 'score'], true) || ($dataset !== null && ! Str::isUuid($dataset))) {
                $this->error('Choose publish, predict or score, and a valid dataset UUID if supplied.');

                return self::FAILURE;
            }
            $tournaments->assertQueue();
            if ($mode === 'publish') {
                $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
                if ($limit === false || $limit < 1 || $limit > 8) {
                    $this->error('Publication dispatch limit must be between 1 and 8.');

                    return self::FAILURE;
                }
                if ($dataset !== null && ! DB::table('intelligence_tournaments')->where('dataset_id', $dataset)->exists()) {
                    $this->error('Tournament results missing.');

                    return self::FAILURE;
                }
                $sources = $dataset !== null ? [(object) ['dataset_id' => $dataset]] : $candidates->eligibleHeads();
                $queued = 0;
                foreach ($sources as $source) {
                    if ($candidates->unpublishedLegacyLeader($source->dataset_id) && PublishTournamentShadow::enqueue($source->dataset_id)) {
                        $queued++;
                        if ($queued >= $limit) {
                            break;
                        }
                    }
                }
                $this->info("Legacy shadow publication jobs queued: {$queued}.");
            } else {
                $models = DB::table('tournament_shadow_models')->select('shadow_model_id');
                if ($dataset !== null) {
                    $models->where('dataset_id', $dataset);
                }
                $queued = 0;
                foreach ($models->cursor() as $model) {
                    $queued += (int) RunTournamentShadow::enqueue($model->shadow_model_id, $mode);
                }
                $this->info("Legacy shadow {$mode} jobs queued: {$queued}.");
            }

            return self::SUCCESS;
        } catch (Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }
}
