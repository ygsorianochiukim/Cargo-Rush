<?php

declare(strict_types=1);

namespace App\Domain\Finance\Mail;

use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

final class DailyCashReport extends Mailable
{
    /** @param list<string> $lines */
    public function __construct(private string $company, private string $day, private array $lines) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->company.' | Daily cash report | '.CarbonImmutable::parse($this->day)->format('F j, Y'));
    }

    public function content(): Content
    {
        $rows = explode("\n", str_replace('**', '', implode("\n", $this->lines)));

        return new Content(view: 'mail.daily-cash-report', with: [
            'company' => $this->company,
            'heading' => array_shift($rows),
            'rows' => $rows,
        ]);
    }
}
