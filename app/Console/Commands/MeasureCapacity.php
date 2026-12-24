<?php

namespace App\Console\Commands;

use App\Domain\Operations\PlatformNode;
use App\Domain\Operations\PlatformRelease;
use App\Domain\Operations\WorkerCapacity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

final class MeasureCapacity extends Command
{
    protected $signature = 'trademinator:capacity-sample';

    protected $description = 'Run a due local worker calibration when resources permit';

    public function handle(PlatformNode $node, PlatformRelease $release, WorkerCapacity $capacity): int
    {
        if (! config('platform.registered') || ! $node->has('worker') || $node->drained()) {
            return self::SUCCESS;
        }
        if ($node->distributed()) {
            $release->ready();
        }
        Cache::lock('m8:probe-capacity:'.$node->hostname(), 120)->get(function () use ($capacity) {
            if ($result = $capacity->measure()) {
                $this->line(json_encode($result, JSON_THROW_ON_ERROR));
            }
        });

        return self::SUCCESS;
    }
}
