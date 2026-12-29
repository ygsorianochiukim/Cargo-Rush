<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Services;

use App\Domain\Billing\Services\TaxService;
use App\Domain\Customer\Models\Customer;
use App\Domain\Marketing\Services\MarketingBrand;
use App\Domain\Marketing\Services\MarketingContact;
use App\Domain\Pricing\Models\CustomerRate;
use App\Domain\Pricing\Models\CustomerRateCard;
use App\Domain\Pricing\Models\FreightRate;
use App\Domain\Pricing\Models\FreightService;
use App\Domain\Pricing\Models\PricingBracket;
use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Services\LogoStore;
use App\Domain\Tenancy\Support\RateBook;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class FreightDocuments
{
    public function __construct(
        private readonly LogoStore $logos,
        private readonly TaxService $taxes,
        private readonly RateBook $rateBook,
        private readonly FuelIndex $fuel,
    ) {}

    /** @param Collection<int, FreightRate> $rates */
    public function sheet(Company $company, string $mode, Collection $rates): string
    {
        $groups = $rates->groupBy(fn (FreightRate $rate) => $rate->service->value);
        $sections = collect(FreightService::forMode($mode))->map(fn (FreightService $service) => [
            'service' => $service,
            'rates' => $groups->get($service->value, collect()),
        ])->filter(fn (array $section) => $section['rates']->isNotEmpty());

        return $this->render($company, ucfirst($mode).' Freight Rate Card', 'Rate card', [
            'sections' => $sections,
            'additionalCharges' => FreightChargeSchedule::forMode($mode, $company),
        ]);
    }

    /** @param Collection<int, TruckSize> $sizes */
    public function truckingSheet(Company $company, Collection $sizes): string
    {
        return $this->render($company, 'Trucking Rate Card', 'Rate card', [
            'truckRates' => $sizes->map(function (TruckSize $size): array {
                $mode = $size->quotationPricingMode();

                return [
                    'name' => $size->name,
                    'cbm' => $size->cbm,
                    'weight' => in_array($mode, ['weight', 'combined'], true) ? $size->quotation_weight_tier : null,
                    'distance' => in_array($mode, ['distance', 'combined'], true) ? [
                        'per_km_cents' => $size->quotation_per_km_cents,
                        'tier' => $size->quotation_distance_tier,
                    ] : null,
                ];
            }),
            'additionalCharges' => TruckingChargeTerms::groups($company, sizes: $sizes),
            'truckingVatRateBp' => $this->rateBook->chargesVat() ? $this->rateBook->vatRateBp() : null,
            'vatNote' => $this->rateBook->chargesVat() ? 'VAT included in listed prices.' : null,
        ], public: true);
    }

    public function cdiSheet(Company $company, Customer $customer, ?CustomerRateCard $card = null): string
    {
        $rates = $customer->rates()->where('rate_card_id', $card?->id)->bookable()->orderBy('label')->orderBy('id')->get();
        $fixed = $rates->reject(fn (CustomerRate $rate): bool => isset($rate->zone_rate['company_band']));
        if ($card && $fixed->count() === $rates->count()) {
            return $this->render($company, $card->name.' Rate Card', 'Rate card', [
                'account' => $customer->name,
                'namedRates' => $fixed,
            ]);
        }
        if ($rates->isEmpty() && $customer->isCdiCdo()) {
            $rows = PricingZone::query()->active()->inBandOrder()->with('brackets')->get()
                ->flatMap(fn (PricingZone $zone) => $zone->brackets->map(fn (PricingBracket $bracket) => $this->cdiBandRow($zone, $bracket, $bracket->label)));
            $fuel = ['mode' => 'live', 'price_per_litre_cents' => null];
        } else {
            $rows = $rates->filter(fn (CustomerRate $rate): bool => isset($rate->zone_rate['company_band']))
                ->sortBy(['zone_rate.company_band.position', 'zone_rate.band.min_km', 'zone_rate.band.code', 'zone_rate.company_bracket.position'])
                ->map(function (CustomerRate $rate): ?array {
                    $rules = $rate->zone_rate;
                    $zone = new PricingZone([...$rules['band'], 'diesel_baseline_cents' => $rules['diesel_baseline_cents']]);
                    $bracket = new PricingBracket([...$rules['bracket'], 'base_cents' => $rate->amount_cents]);
                    $prefix = "{$zone->code} · {$zone->band()} · ";

                    return $this->cdiBandRow($zone, $bracket, Str::after($rate->label, $prefix));
                });
            $fuel = $customer->rateFuelPreference();
        }
        $rows = $rows->filter();
        abort_if($rows->isEmpty(), 404, 'No active bands are available to download.');

        $vatRateBp = $this->taxes->on(0, $customer)->vat_rate_bp;

        $title = $card?->name ?? ($customer->isCdiCdo() ? 'CDI' : $customer->name);

        return $this->render($company, $title.' Trucking Rate Card', 'Rate card', [
            'account' => $customer->name,
            'cdiBands' => $rows,
            'namedRates' => $card && $fixed->isNotEmpty() ? $fixed : null,
            'cdiFuelMode' => $fuel['mode'],
            'cdiDieselPrice' => match ($fuel['mode']) {
                'none' => null,
                'fixed' => $fuel['price_per_litre_cents'],
                default => $this->fuel->currentPriceCents(),
            },
            'additionalCharges' => FreightChargeSchedule::forMode('truck', $company),
            'truckingVatRateBp' => $vatRateBp > 0 ? $vatRateBp : null,
            'vatNote' => $vatRateBp > 0
                ? ($this->rateBook->pricesIncludeVat() ? 'VAT included in listed prices.' : 'VAT is added to listed prices.') : null,
        ]);
    }

    private function cdiBandRow(PricingZone $zone, PricingBracket $bracket, string $vehicle): ?array
    {
        $start = max($zone->min_km, $bracket->min_km ?? 0);
        $end = min($zone->max_km ?? PHP_INT_MAX, $bracket->max_km ?? PHP_INT_MAX);
        if ($end <= $start) {
            return null;
        }

        $range = new PricingZone([
            'min_km' => $start,
            'max_km' => $end === PHP_INT_MAX ? null : $end,
        ]);

        return [
            'code' => $zone->code,
            'range' => str_replace(' – ', ' - ', $range->band()),
            'vehicle' => str_replace(' · ', ' / ', $vehicle),
            'base' => (int) $bracket->base_cents,
            'perKm' => (int) $bracket->per_km_cents,
            'perKg' => (int) $bracket->per_kg_cents,
            'minimum' => (int) $bracket->minimum_cents,
            'dieselBaseline' => $this->fuel->baselineFor($zone),
            'dieselStep' => (int) $bracket->diesel_step_cents,
        ];
    }

    public function quote(Company $company, string $mode, FreightRate $rate, int $quantityMilli, ?string $customer): string
    {
        $excess = max(0, $quantityMilli - $rate->included_milli);
        $excessUnitCents = $rate->excessPriceAt($quantityMilli);
        $excessCents = TaxService::roundDiv($excess * $excessUnitCents, 1000);
        $tax = $this->taxes->on($rate->base_cents + $excessCents);

        return $this->render($company, ucfirst($mode).' Freight Quotation', 'Quotation', [
            'additionalCharges' => FreightChargeSchedule::forMode($mode, $company),
            'quote' => [
                'reference' => 'FR-'.Str::ulid(),
                'customer' => $customer,
                'rate' => $rate,
                'quantity' => $quantityMilli,
                'excess' => $excess,
                'excessUnitCents' => $excessUnitCents,
                'excessCents' => $excessCents,
                'net' => $tax->net_cents,
                'vat' => $tax->vat_cents,
                'total' => $tax->net_cents + $tax->vat_cents,
            ],
        ]);
    }

    private function render(Company $company, string $title, string $document, array $data, bool $public = false): string
    {
        $contact = MarketingContact::forCompany($company);
        $logo = $this->logos->dataUri($company->logo_path);
        $brand = resource_path(MarketingBrand::TRUCK_LOGO);
        if ($logo === null && MarketingBrand::appliesTo($company->name) && is_readable($brand)) {
            $logo = 'data:image/png;base64,'.base64_encode((string) file_get_contents($brand));
        }

        $pdf = Pdf::loadView('pricing.freight-document', [
            'title' => $title,
            'document' => $document,
            'logo' => $logo,
            'company' => $company->name,
            'address' => ($public ? null : $company->address) ?: ($contact['address'] ?? null),
            'email' => ($public ? null : $company->contact_email) ?: ($contact['email'] ?? null),
            'phone' => ($public ? null : $company->contact_phone) ?: ($contact['mobile'] ?? null),
            'website' => $contact['website'] ?? null,
            'currency' => $this->rateBook->currency(),
            'date' => now('Asia/Manila')->format('d M Y'),
            'vatNote' => $this->rateBook->chargesVat()
                ? ($this->rateBook->pricesIncludeVat() ? 'VAT included in listed prices.' : 'VAT is added to listed prices.') : null,
            ...$data,
        ])->setPaper('letter');

        if (isset($data['additionalCharges'])) {
            $pdf->render();
            $dompdf = $pdf->getDomPDF();
            $dompdf->getCanvas()->page_text(520, 770, '{PAGE_NUM} / {PAGE_COUNT}', $dompdf->getFontMetrics()->getFont('DejaVu Sans'), 8, [0.29, 0.38, 0.45]);
        }

        return $pdf->output();
    }
}
