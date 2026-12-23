<?php

namespace App\Console\Commands;

use App\Domain\Operations\PlatformRelease;
use App\Jobs\ScheduledMaintenance;
use Illuminate\Console\Command;

final class DispatchMaintenance extends Command
{
    protected $signature = 'trademinator:dispatch-maintenance {task}';

    protected $description = 'Queue a unique archive, kraken or audit maintenance pass on a stable worker';

    public function handle(PlatformRelease $release): int
    {
        $task = $this->argument('task');
        if (! config('platform.distributed') || ! in_array($task, ['archive', 'kraken', 'audit'], true)) {
            $this->error('Choose archive, kraken or audit in distributed mode.');

            return self::FAILURE;
        }
        $release->guard();
        ScheduledMaintenance::dispatch($task);

        return self::SUCCESS;
    }
}
