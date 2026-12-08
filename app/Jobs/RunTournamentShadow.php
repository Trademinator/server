<?php

namespace App\Jobs;

use App\Domain\Intelligence\TournamentShadow;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Throwable;

final class RunTournamentShadow implements ShouldQueue
{
    use Queueable;

    public int $timeout = 600;

    public int $tries = 2;

    // Explicit property default is needed when old queued payloads are unserialized.
    public ?string $dispatchLockOwner = null;

    public function __construct(public string $modelId, public string $mode, ?string $dispatchLockOwner = null)
    {
        $this->dispatchLockOwner = $dispatchLockOwner;
        $this->onConnection(config('intelligence.tournament.connection') ?: null);
        $this->onQueue((string) config('intelligence.tournament.queue', 'tournament'));
    }

    public static function lockKey(string $model, string $mode): string
    {
        return 'trademinator:legacy-shadow-dispatch:'.$model.':'.$mode;
    }

    public static function enqueue(string $model, string $mode): bool
    {
        $lock = Cache::lock(self::lockKey($model, $mode), 7200);
        if (! $lock->get()) {
            return false;
        }
        try {
            Bus::dispatch(new self($model, $mode, $lock->owner()));

            return true;
        } catch (Throwable $error) {
            $lock->release();
            throw $error;
        }
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping('shadow:'.$this->modelId.':'.$this->mode))
            ->dontRelease()->expireAfter(700)];
    }

    public function handle(TournamentShadow $shadow): void
    {
        // Older serialized jobs have no dispatch owner and remain compatible.
        $lock = $this->dispatchLockOwner === null ? null
            : Cache::restoreLock(self::lockKey($this->modelId, $this->mode), $this->dispatchLockOwner);
        if ($lock !== null && (! $lock->isOwnedByCurrentProcess() || ! $lock->refresh(1200))) {
            return;
        }
        if ($this->mode === 'predict') {
            $shadow->predict($this->modelId);
        } elseif ($this->mode === 'score') {
            $shadow->score($this->modelId);
        }
        $lock?->release();
    }

    public function failed(?Throwable $error): void
    {
        if ($this->dispatchLockOwner !== null) {
            Cache::restoreLock(self::lockKey($this->modelId, $this->mode), $this->dispatchLockOwner)->release();
        }
    }
}
