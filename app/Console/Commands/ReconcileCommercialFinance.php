<?php

namespace App\Console\Commands;

use App\Domain\Commercial\Billing\Reconciliation;
use App\Domain\Commercial\CommercialHealth;
use Illuminate\Console\Command;

final class ReconcileCommercialFinance extends Command
{
    protected $signature = 'trademinator:commercial-finance {--full : Reconcile all historical purchases}';

    protected $description = 'Queue provider money reconciliation and pending refunds on the commercial queue';

    public function handle(Reconciliation $reconciliation): int
    {
        $count = $reconciliation->dispatch((bool) $this->option('full'));
        $this->info('Queued '.$count.' purchases for financial reconciliation.');

        CommercialHealth::beat('finance');

        return self::SUCCESS;
    }
}
