<?php

namespace App\Jobs;

use App\Domain\Intelligence\IntelligenceNotReady;
use App\Domain\Intelligence\IntelligenceTrainer;
use App\Domain\Intelligence\KnnSchemaFallback;
use App\Domain\Intelligence\KnowledgeRequestJournal;
use App\Domain\Intelligence\KnowledgeWindow;
use App\Domain\Intelligence\MarketIntelligence;
use App\Domain\Intelligence\ModelStore;
use App\Domain\Intelligence\TrainingImplementation;
use App\Domain\Intelligence\TrainingRuntime;
use App\Domain\Operations\ActionLog;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class TrainMarketIntelligence implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public const CRON = '30 6 * * 6';

    public int $tries = 3;

    public int $timeout;

    public int $uniqueFor = 0;

    public array $backoff = [300, 900];

    public ?string $schema = null;

    public ?string $snapshotDataset = null;

    /** Legacy queued jobs retain their original unique-lock identity. */
    public ?string $trainingImplementationFingerprint = null;

    public function __construct(public string $exchange, public string $symbol, public string $period, public string $week, ?string $schema = null)
    {
        $this->schema = $schema ?? (string) config('intelligence.schema');
        $this->trainingImplementationFingerprint = TrainingImplementation::fingerprint();
        $this->timeout = TrainingRuntime::jobTimeout();
    }

    public function uniqueId(): string
    {
        $schema = $this->schema ?? (string) config('intelligence.schema');

        $identity = ModelStore::marketKey($this->exchange, $this->symbol, $this->period).':'.$this->week.':'.$schema.':'.IntelligenceTrainer::VERSION.':'.KnnSchemaFallback::VERSION.':'.KnowledgeWindow::TRAINING_POLICY;

        return $this->trainingImplementationFingerprint === null
            ? $identity : $identity.':implementation:'.$this->trainingImplementationFingerprint;
    }

    public function displayName(): string
    {
        return self::class.':'.$this->exchange.':'.$this->symbol.':'.$this->period;
    }

    public function handle(MarketIntelligence $intelligence): void
    {
        $key = 'trademinator:intelligence-week:'.$this->uniqueId();
        $lock = Cache::lock($key.':lock', TrainingRuntime::lockSeconds());
        if (! $lock->get()) {
            throw new RuntimeException('Weekly intelligence work is already running.');
        }
        try {
            TrainingRuntime::registerLock($lock);
            if (Cache::has($key)) {
                return;
            }
            if (str_starts_with($this->week, 'daily-history:')
                && ($this->period !== '1d' || app(ModelStore::class)->dailyHistoryGeneration($this->exchange, $this->symbol) !== $this->week)) {
                return;
            }
            if (str_starts_with($this->week, 'expired:')) {
                $report = app(ModelStore::class)->currentReport($this->exchange, $this->symbol, $this->period);
                if ($report !== null
                    && (int) ($report['trained_as_of_ms'] ?? 0) > KnowledgeWindow::fromMs(now()->getTimestampMs())) {
                    return;
                }
            }
            app(ActionLog::class)->write('intelligence.training.started', [
                'exchange' => $this->exchange, 'symbol' => $this->symbol, 'period' => $this->period,
                'job_id' => $this->job?->uuid(), 'queue' => $this->job?->getQueue() ?? config('intelligence.queue'),
                'memory_bytes' => memory_get_usage(true),
            ]);
            if ($this->snapshotDataset === null && $this->job !== null) {
                // Queued training is an AI consumer: it must obtain a validated
                // snapshot with its own OHLCV, Label, and Feature dependencies.
                $journal = app(KnowledgeRequestJournal::class);
                $journal->request($this->exchange, $this->symbol, $this->period, 'snapshot');
                $journal->request($this->exchange, $this->symbol, $this->period, 'ai');
                BuildOwnerDatasetSnapshot::dispatch($this->exchange, $this->symbol, $this->period, true, $this->schema,
                    hash('sha256', $this->uniqueId()))
                    ->onQueue((string) config('intelligence.queue'));
                Cache::put($key, true, now()->addDays(14));

                return;
            }
            try {
                $trained = $intelligence->build($this->exchange, $this->symbol, $this->period,
                    dataset: $this->snapshotDataset,
                    schema: $this->schema ?? (string) config('intelligence.schema'),
                    generation: hash('sha256', $this->uniqueId()),
                    beforePublish: function () use ($lock): void {
                        TrainingRuntime::heartbeat(true);
                        if (! $lock->isOwnedByCurrentProcess()) {
                            throw new RuntimeException('Weekly intelligence lock ownership was lost before publication.');
                        }
                    });
            } catch (IntelligenceNotReady $notReady) {
                $selection = $notReady->diagnostics;
                app(KnowledgeRequestJournal::class)->markBlocked(
                    $this->exchange, $this->symbol, $this->period, 'ai');
                app(ActionLog::class)->write('intelligence.training.skipped', [
                    'exchange' => $this->exchange, 'symbol' => $this->symbol, 'period' => $this->period,
                    'reason' => $selection['reason'] ?? 'insufficient_history', 'outcome' => 'skipped',
                    'feature_rows' => $selection['feature_rows'] ?? 0,
                    'eligible_rows' => max(
                        $selection['potential_history']['core']['potential_mature_rows'] ?? 0,
                        $selection['potential_history']['technical']['potential_mature_rows'] ?? 0,
                    ),
                ]);

                return;
            }
            if (($trained['status'] ?? null) === 'ready') {
                $activeId = app(ModelStore::class)->currentReport(
                    $this->exchange, $this->symbol, $this->period)['model_id'] ?? null;
                $journal = app(KnowledgeRequestJournal::class);
                if ($activeId !== ($trained['model_id'] ?? null)) {
                    $journal->markRetained($this->exchange, $this->symbol, $this->period, 'ai',
                        (int) ($trained['trained_as_of_ms'] ?? now()->getTimestampMs()));
                } else {
                    $journal->markSatisfied(
                        $this->exchange, $this->symbol, $this->period, 'ai',
                        (int) ($trained['trained_as_of_ms'] ?? now()->getTimestampMs())
                    );
                }
            } else {
                app(KnowledgeRequestJournal::class)->markBlocked(
                    $this->exchange, $this->symbol, $this->period, 'ai');
            }
            Cache::put($key, true, now()->addDays(14));
        } finally {
            TrainingRuntime::unregisterLock($lock);
            $lock->release();
        }
    }

    public function failed(?\Throwable $error): void
    {
        app(KnowledgeRequestJournal::class)->fail($this->exchange, $this->symbol,
            $this->period, 'ai', $error?->getMessage() ?? 'Training failed.');
    }
}
