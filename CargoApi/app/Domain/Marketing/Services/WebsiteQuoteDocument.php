<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use App\Domain\Marketing\Models\MarketingLead;
use App\Domain\Tenancy\Services\LogoStore;
use App\Domain\Tenancy\Support\Tenant;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Mail\Message;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

class WebsiteQuoteDocument
{
    public function __construct(private Tenant $tenant, private LogoStore $logos) {}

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

            return $this->instantPdf($lead->reference, $lead->quote_delivery['at'], $instant['shipment'], $instant['option'], $instant['distance_m']);
        }

        $fields = $this->fields($lead);

        return $this->render([
            'reference' => $lead->reference,
            'revision' => $lead->quote_revision,
            'customerName' => $lead->contact_name,
            'customerEmail' => $lead->email,
            'customerPhone' => $lead->phone,
            'pricing' => $pricing,
            'customerCompany' => $fields['Company'] ?? null,
            'fields' => $fields,
            'preparedAt' => $pricing['prepared_at'],
            'currency' => 'PHP',
        ]);
    }

    public function instantPdf(string $reference, string $preparedAt, array $shipment, array $option, int $distanceMetres): string
    {
        $pin = fn (array $point): string => sprintf('%.5f, %.5f', $point['lat'], $point['lng']);
        $lines = [['label' => 'Freight', 'cents' => $option['freight_cents']]];
        if (! empty($option['fuel_cents'])) {
            $lines[] = ['label' => 'Fuel adjustment', 'cents' => $option['fuel_cents']];
        }
        if (array_sum(array_column($lines, 'cents')) !== $option['net_cents']) {
            $lines = [['label' => 'Freight and fuel', 'cents' => $option['net_cents']]];
        }

        return $this->render([
            'reference' => $reference,
            'revision' => null,
            'customerName' => $shipment['name'],
            'customerCompany' => $shipment['company'] ?? null,
            'customerEmail' => $shipment['email'],
            'customerPhone' => $shipment['phone'],
            'preparedAt' => $preparedAt,
            'currency' => $option['currency'],
            'pricing' => [
                'lines' => $lines,
                'subtotal_cents' => $option['net_cents'],
                'vat_cents' => $option['vat_cents'],
                'total_cents' => $option['total_cents'],
                'valid_until' => null,
                'terms' => 'Truck availability and pickup date are confirmed separately.',
            ],
            'fields' => [
                'Service' => $shipment['service'],
                'Vehicle class' => $option['label'].' ('.$option['capacity_cbm'].' CBM)',
                'Pickup' => $shipment['pickup'] ?? null,
                'Pickup pin' => $pin($shipment['origin']),
                'Delivery' => $shipment['dropoff'] ?? null,
                'Delivery pin' => $pin($shipment['destination']),
                'Road distance' => number_format($distanceMetres / 1000, 1).' km',
                'Cargo' => $shipment['cargo'],
                'Weight (kg)' => number_format($shipment['weight_kg']),
                'Volume (CBM)' => $shipment['volume_cbm'],
                'Preferred pickup date' => $shipment['date'] ?? null,
            ],
        ]);
    }

    private function render(array $data): string
    {
        $company = $this->tenant->company();
        $contact = MarketingContact::forCompany($company);
        $logo = $this->logos->dataUri($company?->logo_path);
        $brandPath = resource_path(MarketingBrand::TRUCK_LOGO);
        if ($logo === null && ($company === null || MarketingBrand::appliesTo($company->name)) && is_readable($brandPath)) {
            $logo = 'data:image/png;base64,'.base64_encode((string) file_get_contents($brandPath));
        }

        return Pdf::loadView('marketing.requested-quotation', [
            ...$data,
            'companyName' => $company?->name ?? MarketingBrand::NAME,
            'companyAddress' => $company?->address ?: ($contact['address'] ?? null),
            'companyTin' => $company?->tin,
            'companyEmail' => $company?->contact_email ?: ($contact['email'] ?? null),
            'companyPhone' => $company?->contact_phone ?: ($contact['mobile'] ?? null),
            'logo' => $logo,
            'prepared' => Carbon::parse($data['preparedAt'])->timezone('Asia/Manila')->format('d M Y'),
            'routingCredit' => $data['fields']['Road distance source'] ?? null,
            'fields' => Arr::except($data['fields'], ['Company', 'Road distance source', 'Cargo photos', 'AI photo review (unverified)']),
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
