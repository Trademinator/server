<?php

namespace App\Jobs;

use App\Domain\Commercial\CommercialHealth;
use App\Domain\Commercial\CommercialMonitor;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class AuditCommercialAccount implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 300;

    public int $uniqueFor = 1800;

    public array $backoff = [30, 120, 300];

    public function __construct(public ?string $userId, public string $category, public bool $full = false)
    {
        $this->onQueue('commercial');
        $this->afterCommit();
    }

    public function uniqueId(): string
    {
        return 'commercial-audit:'.$this->category.':'.$this->userId;
    }

    public function handle(CommercialMonitor $monitor): void
    {
        if ($this->category === 'worker') {
            CommercialHealth::beat('worker');

            return;
        }
        $user = User::find($this->userId);
        if ($user) {
            $monitor->run($user, $this->category, $this->full);
        }
    }

    public function failed(\Throwable $error): void
    {
        if ($this->userId) {
            CommercialMonitor::record($this->userId, 'audit_failed', $this->category, ['exception' => $error::class]);
        }
    }
}
