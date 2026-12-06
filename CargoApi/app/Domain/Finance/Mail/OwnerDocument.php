<?php

declare(strict_types=1);

namespace App\Domain\Finance\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class OwnerDocument extends Mailable
{
    public function __construct(
        private readonly string $heading,
        private readonly string $ownerName,
        private readonly string $description,
        private readonly string $company,
        private readonly string $filename,
        private readonly string $pdf,
        private readonly ?string $copyTo = null,
    ) {
        if ($this->copyTo !== null) {
            $this->cc($this->copyTo);
        }
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->heading);
    }

    public function content(): Content
    {
        return new Content(text: 'mail.owner-document', with: [
            'ownerName' => $this->ownerName,
            'description' => $this->description,
            'company' => $this->company,
        ]);
    }

    public function attachments(): array
    {
        return [Attachment::fromData(fn (): string => $this->pdf, $this->filename)->withMime('application/pdf')];
    }

    public function webhookPayload(string $event, string $deliveryId, string $recipient): array
    {
        $content = $this->content();

        return [
            'event' => $event,
            'delivery_id' => $deliveryId,
            'to' => $recipient,
            ...($this->copyTo === null ? [] : ['cc' => $this->copyTo]),
            'subject' => $this->heading,
            'message' => view($content->text, $content->with)->render(),
            'attachment' => [
                'filename' => $this->filename,
                'mime_type' => 'application/pdf',
                'base64' => base64_encode($this->pdf),
            ],
        ];
    }
}
