<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use App\Domain\Marketing\Models\MarketingLead;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Mail\Message;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

class WebsiteQuoteDocument
{
    public const REQUEST_FIELDS = [
        'Company', 'Service', 'Vehicle class', 'Pickup', 'Pickup pin', 'Delivery', 'Delivery pin',
        'Ordered drop-offs', 'Multiple delivery stops', 'Road distance', 'Total route by road',
        'Road distance source', 'Vehicle access', 'Pricing zone', 'Cargo', 'Estimated weight',
        'Weight (kg)', 'Volume (CBM)', 'Preferred pickup date', 'Notes', 'Cargo photos', 'AI photo review (unverified)',
    ];

    public function fields(MarketingLead $lead): array
    {
        if (isset($lead->quote_details['fields'])) {
            return $lead->quote_details['fields'];
        }

        // Older website leads stored their shipment as labeled text.
        $fields = [];
        foreach (preg_split('/\R{2,}/u', (string) $lead->notes) ?: [] as $section) {
            $parts = explode(': ', $section, 2);
            if (count($parts) === 2 && in_array($parts[0], self::REQUEST_FIELDS, true)) {
                $fields[$parts[0]] = $parts[1];
            }
        }

        return $fields;
    }

    public function pdf(MarketingLead $lead): string
    {
        $pricing = $lead->quote_pricing;
        if ($pricing === null) {
            $instant = $lead->quote_details['instant'] ?? null;
            abort_unless($instant !== null && $lead->quote_delivery !== null, 409, 'Save quotation pricing first.');

            return Pdf::loadView('marketing.website-quotation', [
                'reference' => $lead->reference,
                'issued' => Carbon::parse($lead->quote_delivery['at'])->timezone('Asia/Manila')->format('d M Y'),
                'shipment' => $instant['shipment'],
                'option' => $instant['option'],
                'distance' => number_format($instant['distance_m'] / 1000, 1),
            ])->setPaper('a4')->output();
        }

        $fields = $this->fields($lead);

        return Pdf::loadView('marketing.requested-quotation', [
            'quote' => $lead,
            'pricing' => $pricing,
            'customerCompany' => $fields['Company'] ?? null,
            'fields' => Arr::except($fields, ['Company', 'Cargo photos', 'AI photo review (unverified)']),
            'prepared' => Carbon::parse($pricing['prepared_at'])->timezone('Asia/Manila')->format('d M Y'),
        ])->setPaper('a4')->output();
    }

    public function filename(MarketingLead $lead): string
    {
        $reference = preg_replace('/[^A-Za-z0-9_-]/', '-', (string) $lead->reference) ?: $lead->id;
        $revision = $lead->quote_revision ? '-R'.$lead->quote_revision : '';

        return $reference.$revision.'.pdf';
    }

    public function mailer(): string
    {
        $mailer = config('services.marketing.website_quotation_mailer');
        $transport = is_string($mailer) ? config("mail.mailers.{$mailer}.transport") : null;
        abort_unless(in_array($transport, ['smtp', 'ses', 'postmark', 'resend'], true), 503, 'Quotation email delivery is not configured.');

        return $mailer;
    }

    public function email(MarketingLead $lead, string $mailer, string $pdf): void
    {
        $ref = $lead->reference;
        $message = Mail::mailer($mailer)->raw(
            "Your Cargorush Logistics quotation {$ref} is attached. Please reply to this email to arrange your shipment.",
            fn (Message $message) => $message->to($lead->email)
                ->subject("Cargorush Logistics quotation {$ref}")
                ->attachData($pdf, $this->filename($lead), ['mime' => 'application/pdf']),
        );
        abort_if($message === null, 503, 'The mail service did not accept the quotation.');
    }
}
