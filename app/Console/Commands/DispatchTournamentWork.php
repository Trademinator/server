<?php

namespace App\Console\Commands;

use App\Domain\Intelligence\DistributedTournament;
use Illuminate\Console\Command;
use Throwable;

final class DispatchTournamentWork extends Command
{
    protected $signature = 'trademinator:tournament-work {--limit=12 : Maximum step messages per tick}';

    protected $description = 'Recover expired fair-tournament step leases and replenish the bounded queue';

    public function handle(DistributedTournament $tournaments): int
    {
        try {
            $limit = filter_var($this->option('limit'), FILTER_VALIDATE_INT);
            if ($limit === false) {
                $this->error('Invalid dispatch limit.');

                return self::FAILURE;
            }
            $result = $tournaments->dispatch($limit);
            $this->info('Tournament work: '.json_encode($result, JSON_THROW_ON_ERROR));

            return $result['errors'] ? self::FAILURE : self::SUCCESS;
        } catch (Throwable $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }
    }
}
