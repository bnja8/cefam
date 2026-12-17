<?php
// Propósito: Construye un mensaje de correo institucional con su asunto y plantilla.

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class SystemMessage extends Mailable implements ShouldQueue
{
    use Queueable;
    use SerializesModels;

    public function __construct(
        public readonly string $title,
        public readonly string $message,
        public readonly ?string $actionLabel = null,
        public readonly ?string $actionUrl = null
    ) {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->title);
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.system-message',
            with: [
                'title' => $this->title,
                'message' => $this->message,
                'actionLabel' => $this->actionLabel,
                'actionUrl' => $this->actionUrl,
            ]
        );
    }
}
