<?php

namespace App\Jobs;

use App\Domain\Intelligence\DistributedTournament;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Disposable wakeup for one durable, independently bounded research step. */
final class EvaluateTournamentStep implements ShouldQueue
{
    use Queueable;

    public int $timeout = DistributedTournament::JOB_TIMEOUT;

    // The database owns retry/lease recovery, not the transport's attempt counter.
    public int $tries = 1;

    public bool $failOnTimeout = true;

    public function __construct(
        public string $runId,
        public string $stepId,
        public string $datasetId,
        public string $leaseToken,
        public int $queueRequestedAt,
        public ?string $effortHint = null,
    ) {
        $this->onConnection(config('intelligence.tournament.connection') ?: null);
        $this->onQueue((string) config('intelligence.tournament.queue', 'tournament'));
    }

    public function handle(DistributedTournament $tournament): void
    {
        $tournament->work($this->runId, $this->stepId, $this->leaseToken);
    }

    public function failed(?Throwable $error): void
    {
        app(DistributedTournament::class)->retry($this->runId, $this->stepId, $this->leaseToken,
            'queue_failure: '.($error === null ? 'unknown' : $error::class));
    }
}
