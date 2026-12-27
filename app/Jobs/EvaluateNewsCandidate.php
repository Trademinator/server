<?php

namespace App\Jobs;

use App\Domain\News\NewsCapacity;
use App\Domain\News\NewsEvaluation;
use App\Domain\News\NewsTournament;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

final class EvaluateNewsCandidate implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 55;

    public int $uniqueFor = 600;

    public bool $failOnTimeout = true;

    public function __construct(public int $candidateId, public int $step)
    {
        $this->onConnection(config('intelligence.tournament.connection'));
        $this->onQueue(config('intelligence.tournament.queue'));
    }

    public function uniqueId(): string
    {
        return $this->candidateId.':'.$this->step;
    }

    public function handle(NewsTournament $tournament): void
    {
        if (! NewsTournament::enabled()) {
            return;
        }
        $candidate = DB::table('news_candidates')->find($this->candidateId);
        if (! $candidate || $candidate->step !== $this->step) {
            return;
        }
        $run = DB::table('news_tournaments')->find($candidate->run_id);
        if (! $run || $run->status !== ($this->step === 3 ? 'holdout' : 'validation') || $run->expires_ms <= now()->getTimestampMs()) {
            return;
        }
        $manifest = json_decode($run->manifest, true, flags: JSON_THROW_ON_ERROR);
        [$algorithm,,$dimensions] = $manifest['plans'][$candidate->name];
        // An unprofiled worker leaves the durable step pending for another node.
        if (! NewsCapacity::allows($algorithm, count($manifest['holdout']['train']), $dimensions)) {
            return;
        }
        $changes = NewsEvaluation::evaluate($run, $candidate, $manifest);
        DB::transaction(function () use ($changes, $run, $tournament) {
            $current = DB::table('news_tournaments')->lockForUpdate()->find($run->id);
            if (! $current || $current->status !== $run->status) {
                return;
            }
            if (DB::table('news_candidates')->where(['id' => $this->candidateId, 'step' => $this->step])->update($changes)) {
                $tournament->advance($run->id);
            }
        });
    }

    public function failed(?\Throwable $exception): void
    {
        DB::transaction(function () {
            $candidate = DB::table('news_candidates')->find($this->candidateId);
            if (! $candidate) {
                return;
            }
            $run = DB::table('news_tournaments')->lockForUpdate()->find($candidate->run_id);
            if ($run && in_array($run->status, ['validation', 'holdout'], true)
                && DB::table('news_candidates')->where('id', $this->candidateId)->value('step') === $this->step) {
                NewsTournament::close($run->id, 'incomplete_evaluation');
            }
        });
    }
}
