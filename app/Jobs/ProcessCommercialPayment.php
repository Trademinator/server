<?php

namespace App\Jobs;

use App\Domain\Commercial\Payments\PaymentProcessing;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class ProcessCommercialPayment implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 120;

    public int $uniqueFor = 180;

    public array $backoff = [30, 60, 120];

    public function __construct(public readonly string $kind, public readonly string $id)
    {
        $this->onQueue('commercial');
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return $this->kind.':'.$this->id;
    }

    public function handle(PaymentProcessing $payments): void
    {
        if ($this->kind === 'checkout') {
            $payments->processCheckout($this->id);
        } elseif ($this->kind === 'retry') {
            $payments->processRetry($this->id);
        } elseif ($this->kind === 'attempt') {
            $payments->processAttempt($this->id);
        }
    }
}
