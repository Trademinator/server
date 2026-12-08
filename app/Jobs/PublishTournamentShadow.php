<?php

namespace App\Jobs;

use App\Domain\Intelligence\TournamentShadow;
use App\Domain\Operations\WorkerRegistry;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Legacy research refit only. Exact fair challenger artifacts belong to M5.4.5. */
final class PublishTournamentShadow implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 2;

    public bool $failOnTimeout = true;

    public array $backoff = [120];

    public function __construct(public string $datasetId, public string $dispatchLockOwner)
    {
        $this->onConnection(config('intelligence.tournament.connection') ?: null);
        $this->onQueue((string) config('intelligence.tournament.queue', 'tournament'));
    }

    public static function lockKey(string $dataset): string
    {
        return 'trademinator:legacy-shadow-publish:'.$dataset;
    }

    public static function enqueue(string $dataset): bool
    {
        $lock = Cache::lock(self::lockKey($dataset), 7200);
        if (! $lock->get()) {
            return false;
        }
        try {
            Bus::dispatch(new self($dataset, $lock->owner()));

            return true;
        } catch (Throwable $error) {
            $lock->release();
            throw $error;
        }
    }

    public function handle(TournamentShadow $shadow): void
    {
        $lock = Cache::restoreLock(self::lockKey($this->datasetId), $this->dispatchLockOwner);
        if (! $lock->isOwnedByCurrentProcess()) {
            return;
        }
        // Extend only the owned dispatch lease before the bounded fit. This
        // keeps another dispatch from racing a late-starting queued job.
        if (! $lock->refresh(1200)) {
            return;
        }
        $execution = Cache::lock(self::lockKey($this->datasetId).':execution', 720);
        if (! $execution->get()) {
            return;
        }
        try {
            if (! $lock->isOwnedByCurrentProcess()) {
                return;
            }
            if (app()->bound(WorkerRegistry::class)) {
                app(WorkerRegistry::class)->guard(force: true);
            }
            $shadow->publish($this->datasetId);
            $lock->release();
        } finally {
            $execution->release();
        }
    }

    public function failed(?Throwable $error): void
    {
        Cache::restoreLock(self::lockKey($this->datasetId), $this->dispatchLockOwner)->release();
    }
}
