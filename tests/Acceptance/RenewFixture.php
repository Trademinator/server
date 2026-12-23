<?php

use App\Domain\Commercial\MarketHours;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class RenewFixture implements ShouldQueue
{
    use Queueable;

    public function handle(MarketHours $hours): void
    {
        $hours->renew(User::firstOrFail());
        // Die after the real transaction commits and before the worker acknowledges delivery.
        if ($this->attempts() === 1) {
            exit(73);
        }
    }
}
