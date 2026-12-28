<?php

namespace App\Jobs;

use App\Domain\News\HistoricalStudy;
use App\Domain\Operations\MachineResources;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class StudyEventHistory implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 300;

    public int $tries = 1;

    public function __construct(public int $lane)
    {
        $this->onQueue(config('history_backfill.queue'));
    }

    public function uniqueId(): string
    {
        return (string) $this->lane;
    }

    public function handle(HistoricalStudy $study): void
    {
        if (! config('history_backfill.enabled') || MachineResources::sample()['busy']) {
            return;
        }
        $deadline = microtime(true) + 12;
        for ($i = 0; $i < 12 && microtime(true) < $deadline; $i++) {
            if (! $study->run($i === 0)) {
                break;
            }
        }
    }
}
