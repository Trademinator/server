<?php

namespace App\Notifications;

use App\Domain\Commercial\Billing\InvoiceProvider;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;

final class CommercialInvoice extends Notification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly string $documentId)
    {
        $this->onQueue('commercial');
        $this->afterCommit();
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $document = DB::table('commercial_documents')->where('id', $this->documentId)->where('user_id', $notifiable->getKey())->firstOrFail();

        return (new MailMessage)->subject($document->number)->line('Your billing document is attached.')
            ->attachData(app(InvoiceProvider::class)->pdf([$document]), $document->number.'.pdf', ['mime' => 'application/pdf']);
    }
}
