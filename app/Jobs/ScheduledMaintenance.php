<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

final class ScheduledMaintenance implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout;

    public int $backoff = 300;

    public function __construct(public string $mode)
    {
        $this->timeout = match ($mode) {
            'archive' => 7200, 'kraken' => 86100, 'audit' => 21000,
        };
        $this->onQueue($mode === 'archive' ? config('archive.portable_queue') : config('history_backfill.queue'));
    }

    public function uniqueId(): string
    {
        return $this->mode;
    }

    public function uniqueFor(): int
    {
        return 2 * ($this->timeout + 600);
    }

    public function handle(): void
    {
        $code = match ($this->mode) {
            'archive' => Artisan::call('trademinator:archive-eligible-tickers'),
            'kraken' => Artisan::call('trademinator:kraken-history'),
            'audit' => Artisan::call('trademinator:backfill-ohlcv', ['--audit' => true]),
        };
        if ($code !== 0) {
            throw new RuntimeException('Scheduled maintenance failed for '.$this->mode);
        }
    }
}
