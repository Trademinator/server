<?php

namespace App\Jobs;

use App\Domain\Intelligence\FairShadowSession;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** Disposable, deduplicated wakeup for a durable shadow session. */
final class RunFairShadow implements ShouldQueue
{
    use Queueable;

    public int $timeout;

    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(public string $sessionId, public string $datasetId,
        public string $mode, public string $dispatchLockOwner)
    {
        $this->timeout = $mode === 'score' ? 600 : 180;
        $this->onConnection(config('intelligence.tournament.connection') ?: null);
        $this->onQueue((string) config('intelligence.tournament.queue', 'tournament'));
    }

    public static function lockKey(string $session, string $mode): string
    {
        return 'trademinator:fair-shadow-dispatch:'.$session.':'.$mode;
    }

    public static function enqueue(string $session, string $dataset, string $mode): bool
    {
        $lock = Cache::lock(self::lockKey($session, $mode), 1200);
        if (! $lock->get()) {
            return false;
        }
        try {
            Bus::dispatch(new self($session, $dataset, $mode, $lock->owner()));

            return true;
        } catch (Throwable $error) {
            $lock->release();
            throw $error;
        }
    }

    public function handle(FairShadowSession $sessions): void
    {
        $lock = Cache::restoreLock(self::lockKey($this->sessionId, $this->mode), $this->dispatchLockOwner);
        if (! $lock->isOwnedByCurrentProcess() || ! $lock->refresh($this->timeout + 120)) {
            return;
        }
        try {
            match ($this->mode) {
                'capture' => $sessions->capture($this->sessionId),
                'score' => $sessions->score($this->sessionId),
                'labels' => $sessions->refreshLabels($this->sessionId),
                default => throw new \RuntimeException('Invalid fair-shadow work mode.'),
            };
        } finally {
            $lock->release();
        }
    }

    public function failed(?Throwable $error): void
    {
        Cache::restoreLock(self::lockKey($this->sessionId, $this->mode), $this->dispatchLockOwner)->release();
    }
}
