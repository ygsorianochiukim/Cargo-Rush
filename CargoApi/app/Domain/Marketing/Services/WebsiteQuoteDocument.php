<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use App\Domain\Billing\Services\TaxService;
use App\Domain\Marketing\Models\MarketingLead;
use App\Domain\Tenancy\Services\LogoStore;
use App\Domain\Tenancy\Support\RateBook;
use App\Domain\Tenancy\Support\Tenant;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Mail\Message;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;

class WebsiteQuoteDocument
{
    public function __construct(private Tenant $tenant, private LogoStore $logos, private RateBook $rates) {}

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

    public function estimatePdf(string $reference, array $estimate): string
    {
        $dropoffs = $estimate['dropoffs'] ?? [];
        $pins = $estimate['route_pins'] ?? [];
        $pin = static fn (int $index): ?string => isset($pins[$index])
            ? sprintf('%.6f, %.6f', $pins[$index]['lat'], $pins[$index]['lng']) : null;
        $stops = array_map(fn (string $address, int $index): array => [
            'number' => $index + 1, 'address' => $address, 'pin' => $this->mapUrl($pin($index + 1) ?? ''),
            'leg' => null, 'running' => null,
        ], $dropoffs, array_keys($dropoffs));

        $charges = array_sum(array_column($estimate['lines'], 'cents'));
        $vatInclusive = $estimate['mode'] === 'truck' && $dropoffs !== [];
        $rate = $vatInclusive && $this->rates->chargesVat() ? $this->rates->vatRateBp() : 0;
        $subtotal = TaxService::roundDiv($charges * 10_000, 10_000 + $rate);
        $vat = $vatInclusive ? $charges - $subtotal : (int) $estimate['vat_cents'];

        return $this->render([
            'reference' => $reference,
            'title' => $estimate['mode'] === 'truck' ? 'Trucking Quotation' : 'Freight Quotation',
            'isEstimate' => true,
            'revision' => null,
            'customerName' => $estimate['customer'] ?? null,
            'customerCompany' => null,
            'customerEmail' => null,
            'customerPhone' => null,
            'customerContact' => $estimate['contact'] ?? null,
            'preparedAt' => $estimate['saved_at'] ?? now()->toIso8601String(),
            'currency' => 'PHP',
            'rateSource' => $estimate['rate_source'] ?? null,
            'vatSource' => $estimate['vat_source'] ?? null,
            'resolution' => $estimate['resolution'] ?? null,
            'pricing' => [
                'lines' => $estimate['lines'],
                'vat_inclusive' => $vatInclusive,
                'subtotal_cents' => $subtotal,
                'vat_cents' => $vat,
                'total_cents' => $subtotal + $vat,
                'valid_until' => $estimate['valid_until'] ?? null,
                'terms' => 'Subject to route availability, rate confirmation and any applicable accessorial charges.',
            ],
            'fields' => [
                'Service' => $estimate['service'],
                'Route' => $dropoffs === [] ? $estimate['route'] : null,
                'Shipment' => $estimate['shipment'],
                'Cargo' => $estimate['cargo'] ?? null,
                'Pickup' => $estimate['pickup'] ?? null,
                'Pickup pin' => $pin(0),
                'Delivery' => $dropoffs === [] ? ($estimate['delivery'] ?? null) : null,
                'Total route by road' => isset($estimate['route_metres'])
                    ? rtrim(rtrim(number_format($estimate['route_metres'] / 1000, 3), '0'), '.').' km' : null,
                'Lead time' => $estimate['lead_time'] ?? null,
                'Notes' => implode("\n", $estimate['notes']),
            ],
            'dropoffs' => $stops,
        ]);
    }

    private function render(array $data): string
    {
        $company = $this->tenant->company();
        $contact = MarketingContact::forCompany($company);
        $isCargoRush = $company === null || MarketingBrand::appliesTo($company->name);
        $logo = $this->logos->dataUri($company?->logo_path);
        $brandPath = resource_path(MarketingBrand::TRUCK_LOGO);
        if ($logo === null && $isCargoRush && is_readable($brandPath)) {
            $logo = 'data:image/png;base64,'.base64_encode((string) file_get_contents($brandPath));
        }

        return Pdf::loadView('marketing.requested-quotation', [
            'title' => 'Trucking Quotation',
            'isEstimate' => false,
            ...$data,
            'companyName' => $company?->name ?? MarketingBrand::NAME,
            'companyAddress' => $company?->address ?: ($contact['address'] ?? null),
            'companyTin' => $company?->tin,
            'companyEmail' => $isCargoRush ? 'cargorush.service@gmail.com' : ($company?->contact_email ?: ($contact['email'] ?? null)),
            'companyPhone' => $isCargoRush ? '+639175407488' : ($company?->contact_phone ?: ($contact['mobile'] ?? null)),
            'logo' => $logo,
            'prepared' => Carbon::parse($data['preparedAt'])->timezone('Asia/Manila')->format('d M Y'),
            'routingCredit' => $data['fields']['Road distance source'] ?? null,
            'shipment' => $this->shipment($data['fields'], $data['dropoffs'] ?? []),
        ])->setPaper('a4')->output();
    }

    private function shipment(array $fields, array $stops): array
    {
        $labels = ['Cargo', 'Weight (kg)', 'Volume (CBM)', 'Service', 'Vehicle class', 'Pricing zone', 'Preferred pickup date', 'Estimated weight', 'Route', 'Shipment', 'Lead time'];
        $facts = array_filter(array_replace(array_fill_keys($labels, null), Arr::only($fields, $labels)), filled(...));

        $locations = [];
        foreach (['Pickup', 'Delivery'] as $label) {
            $address = $fields[$label] ?? null;
            $pin = $this->mapUrl((string) ($fields[$label.' pin'] ?? ''));
            if (filled($address) || $pin !== null) {
                $locations[$label] = ['address' => $address, 'pin' => $pin];
            }
        }

        $stopNotes = [];
        foreach (preg_split('/\R/u', (string) ($fields['Ordered drop-offs'] ?? '')) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line === 'Leg distance / running total') {
                continue;
            }
            if (! preg_match('/\ADrop-off\s+(\d+)\s*(?:(?:\x{00B7}|:|-)\s*|$)(.*)\z/u', $line, $match)) {
                $stopNotes[] = $line;

                continue;
            }

            // The website appends the optional coordinates and distances after the address.
            $parts = explode(' · ', $match[2]);
            $leg = $running = null;
            if (preg_match('/\A(\d+(?:\.\d+)?)\s*\/\s*(\d+(?:\.\d+)?)\s+km\z/', trim((string) end($parts)), $distance)) {
                [, $leg, $running] = $distance;
                array_pop($parts);
            }

            $pin = $this->mapUrl((string) end($parts));
            if ($pin !== null) {
                array_pop($parts);
            }
            $stops[] = ['number' => $match[1], 'address' => implode(' · ', $parts), 'pin' => $pin, 'leg' => $leg, 'running' => $running];
        }

        return array_filter([
            'facts' => $facts,
            'locations' => $locations,
            'stops' => $stops,
            'hasLegs' => collect($stops)->contains(fn (array $stop) => $stop['leg'] !== null),
            'stopNotes' => implode("\n", $stopNotes),
            'distance' => ($fields['Total route by road'] ?? null) ?: ($fields['Road distance'] ?? null),
            'multipleStops' => $stops === [] && $stopNotes === [] && ($fields['Multiple delivery stops'] ?? null) === 'Yes',
            'vehicleAccess' => $fields['Vehicle access'] ?? null,
            'notes' => $fields['Notes'] ?? null,
        ], fn ($value) => $value !== false && filled($value));
    }

    private function mapUrl(string $pin): ?string
    {
        if (! preg_match('~\A(?:https://www\.google\.com/maps\?q=)?(-?\d{1,3}(?:\.\d+)?)\s*,\s*(-?\d{1,3}(?:\.\d+)?)\z~', trim($pin), $match)) {
            return null;
        }
        [, $lat, $lng] = $match;

        return abs((float) $lat) <= 90 && abs((float) $lng) <= 180 ? "https://www.google.com/maps?q={$lat},{$lng}" : null;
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
