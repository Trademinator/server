<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class MissingExchangeRuleNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public array $backoff = [60, 300, 1800];

    public function __construct(
        public readonly string $exchange,
        public readonly string $symbol,
        public readonly string $rule,
    ) {
        $this->onQueue('default');
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    /** Store the dashboard notification immediately, without waiting for email delivery. */
    public function viaConnections(): array
    {
        return ['database' => 'sync'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'Missing exchange trading rule',
            'message' => "{$this->exchange} {$this->symbol}: {$this->rule} is missing from CCXT and needs review.",
            'exchange' => $this->exchange,
            'symbol' => $this->symbol,
            'rule' => $this->rule,
            'url' => route('owner.market-rule-fallbacks'),
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Trademinator Server: missing exchange trading rule')
            ->line("CCXT did not provide {$this->rule} for {$this->symbol} on {$this->exchange}.")
            ->line('The Server created an unresolved fallback record. Review the official exchange documentation and enter the verified value in the owner dashboard.')
            ->action('Review missing exchange rules', route('owner.market-rule-fallbacks'));
    }
}
