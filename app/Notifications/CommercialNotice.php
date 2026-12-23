<?php

namespace App\Notifications;

use App\Domain\Commercial\CommercialHealth;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

final class CommercialNotice extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public array $backoff = [60, 300, 1800];

    public static function sendSafely(User $user, string $title, string $message, bool $mailOnly = false, ?string $deliveryKey = null): void
    {
        DB::afterCommit(function () use ($user, $title, $message, $mailOnly, $deliveryKey) {
            try {
                self::track($deliveryKey, 'queued');
                $user->notify((new self($title, $message, $mailOnly, $deliveryKey))->onQueue('commercial'));
            } catch (\Throwable $error) {
                self::track($deliveryKey, 'failed');
                report($error);
            }
        });
    }

    public function failed(\Throwable $error): void
    {
        self::track($this->deliveryKey ?? null, 'failed');
        logger()->error('Commercial notice delivery failed', ['notice_id' => $this->id, 'exception_type' => $error::class]);
    }

    public function __construct(public readonly string $title, public readonly string $message, public readonly bool $mailOnly = false, public readonly ?string $deliveryKey = null)
    {
        $this->afterCommit();
    }

    public static function track(?string $key, string $state): void
    {
        if (! $key) {
            return;
        }
        try {
            CommercialHealth::beat($key, $state);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    public function via(object $notifiable): array
    {
        return $this->mailOnly ? ['mail'] : ['database', 'mail'];
    }

    public function viaConnections(): array
    {
        return ['database' => 'sync'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)->subject(__($this->title))->line(__($this->message))
            ->action('Manage subscription', route('subscription.index'));
    }

    public function toArray(object $notifiable): array
    {
        return ['title' => $this->title, 'message' => $this->message];
    }
}
