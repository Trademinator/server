<?php

namespace App\Jobs;

use App\Domain\Commercial\Billing\Reconciliation;
use App\Domain\Commercial\Billing\Refunds;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ReconcileCommercialFinance implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 300;

    public int $uniqueFor = 600;

    public array $backoff = [30, 120, 300];

    public function __construct(public readonly string $kind, public readonly string $id, public readonly ?string $cursor = null)
    {
        $this->onQueue('commercial');
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return 'finance:'.$this->kind.':'.$this->id.':'.($this->cursor ?? 'start');
    }

    public function handle(Reconciliation $reconciliation, Refunds $refunds): void
    {
        if ($this->kind === 'purchase') {
            $reconciliation->purchase($this->id);
        } elseif ($this->kind === 'refund') {
            $refunds->process($this->id);
        } elseif ($this->kind === 'scan') {
            $reconciliation->scan($this->id);
        }
    }
}
