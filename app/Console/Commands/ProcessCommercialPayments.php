<?php

namespace App\Console\Commands;

use App\Domain\Commercial\Payments\PaymentProcessing;
use Illuminate\Console\Command;

final class ProcessCommercialPayments extends Command
{
    protected $signature = 'trademinator:commercial-payments';

    protected $description = 'Queue provider confirmation, monthly purchases and scheduled payment retries';

    public function handle(PaymentProcessing $payments): int
    {
        $this->info('Queued '.$payments->dispatchDue().' payment checks.');

        return self::SUCCESS;
    }
}
