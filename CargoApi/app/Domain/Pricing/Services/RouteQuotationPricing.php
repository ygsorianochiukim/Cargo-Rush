<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Services;

use App\Domain\Billing\Services\TaxService;
use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Tenancy\Support\RateBook;

/** Published route prices include VAT. Round each excess line once, as in the quotation portal. */
final class RouteQuotationPricing
{
    public function __construct(private readonly RateBook $rates) {}

    private function tiers(TruckSize $size): array
    {
        $mode = $size->quotationPricingMode();
        $tiers = [];
        if (in_array($mode, ['weight', 'combined'], true)) {
            $tier = $size->quotation_weight_tier;
            $tiers[] = ['weight', 'kg', $tier['included_grams'], $tier['base_cents'], $tier['per_kg_cents']];
        }
        if (in_array($mode, ['distance', 'combined'], true)) {
            $tier = $size->quotation_distance_tier;
            $tiers[] = ['distance', 'km', $tier['included_metres'] ?? 0, $tier['base_cents'] ?? null, $size->quotation_per_km_cents];
        }

        return $tiers;
    }

    private function quantity(int $units): string
    {
        return rtrim(rtrim(number_format($units / 1000, 3), '0'), '.');
    }

    private function money(int $cents): string
    {
        return '₱'.number_format($cents / 100, 2);
    }

    public function summary(TruckSize $size): string
    {
        $terms = [];
        foreach ($this->tiers($size) as [, $unit, $included, $base, $rate]) {
            if ($base !== null) {
                $terms[] = $this->money($base).' up to '.$this->quantity($included)." $unit";
            }
            $terms[] = $this->money($rate).($base === null ? " per $unit" : " per extra $unit");
        }

        return implode(' · ', $terms);
    }

    public function estimate(TruckSize $size, int $metres, int $grams): array
    {
        $lines = [];
        foreach ($this->tiers($size) as [$kind, $unit, $included, $base, $rate]) {
            if ($base !== null) {
                $lines[] = [
                    'label' => "Starting $kind charge",
                    'basis' => 'First '.$this->quantity($included)." $unit",
                    'cents' => $base,
                ];
            }
            $extra = ($kind === 'weight' ? $grams : $metres) - $included;
            if ($extra > 0) {
                $lines[] = [
                    'label' => $base === null ? 'Road distance charge' : "Excess $kind charge",
                    'basis' => $this->quantity($extra)." $unit × ".$this->money($rate)."/$unit",
                    'cents' => TaxService::roundDiv($extra * $rate, 1000),
                ];
            }
        }
        $total = array_sum(array_column($lines, 'cents'));
        $vat = $this->rates->chargesVat() ? $this->rates->vatRateBp() : 0;

        return [
            'pricing_basis' => 'route',
            'pricing_km' => $metres / 1000,
            'currency' => 'PHP',
            'lines' => $lines,
            'vat_cents' => $total - TaxService::roundDiv($total * 10_000, 10_000 + $vat),
            'total_cents' => $total,
        ];
    }
}
