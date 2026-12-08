<?php

namespace App\Console\Commands;

use App\Domain\Intelligence\DistributedTournament;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

final class CancelFairTournament extends Command
{
    protected $signature = 'trademinator:tournament-cancel {run : Distributed run UUID} {--force : Confirm cancellation}';

    protected $description = 'Cancel a distributed research run while preserving its completed evidence';

    public function handle(DistributedTournament $tournaments): int
    {
        $run = (string) $this->argument('run');
        if (! Str::isUuid($run) || ! $this->option('force')) {
            $this->error('Supply a run UUID and --force to cancel.');

            return self::FAILURE;
        }
        if (! $tournaments->cancel($run)) {
            $this->error('No matching active distributed run.');

            return self::FAILURE;
        }
        $this->info('Run cancelled. Late worker results will be ignored; existing evidence is retained.');

        return self::SUCCESS;
    }
}
