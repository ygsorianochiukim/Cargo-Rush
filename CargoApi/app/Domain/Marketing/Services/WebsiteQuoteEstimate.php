<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use App\Domain\Marketing\Models\MarketingLead;

class WebsiteQuoteEstimate
{
    public function forRequest(MarketingLead $lead): ?array
    {
        if (isset($lead->quote_details['route_pricing'])) {
            return [
                ...$lead->quote_details['route_pricing'],
                'vat_inclusive' => true,
                'total_cents' => $lead->quote_details['estimate_cents'],
            ];
        }

        $option = $lead->quote_details['instant']['option'] ?? null;
        $amounts = $option === null ? $this->fromWebsiteNotes((string) $lead->notes) : [
            'Freight' => $option['freight_cents'] ?? null,
            'Fuel adjustment' => $option['fuel_cents'] ?? null,
            'Additional drop fee' => $option['additional_drop_cents'] ?? null,
            'VAT' => $option['vat_cents'] ?? null,
        ];
        $total = $lead->quote_details['estimate_cents'] ?? $option['total_cents'] ?? $amounts['Initial estimated amount'] ?? null;
        if ($total === null || $total <= 0) {
            return null;
        }

        $vat = $amounts['VAT'] ?? 0;
        $vat = $vat >= 0 && $vat < $total ? $vat : 0;
        $net = $total - $vat;
        $lines = [];
        foreach (['Freight', 'Fuel adjustment', 'Additional drop fee'] as $label) {
            if (! empty($amounts[$label])) {
                $lines[] = ['label' => $label, 'cents' => $amounts[$label]];
            }
        }
        // Website rates can already include VAT. Use the confirmed net amount when the separate charges do not sum to it.
        if (array_sum(array_column($lines, 'cents')) !== $net) {
            $lines = [['label' => $vat > 0 ? 'Freight and surcharges' : 'Freight', 'cents' => $net]];
        }

        return ['lines' => $lines, 'vat_cents' => $vat, 'total_cents' => $total];
    }

    private function fromWebsiteNotes(string $notes): array
    {
        if (preg_match('/\AWebsite quotation: [^\r\n]+\RTotal: PHP ([\d,]{1,14})\.(\d{2})\R/', $notes, $match)) {
            return ['Initial estimated amount' => (int) str_replace(',', '', $match[1]) * 100 + (int) $match[2]];
        }

        // The website writes the estimate summary first, before any customer-supplied fields.
        if (! str_starts_with($notes, 'Initial estimated amount: ')) {
            return [];
        }

        $amounts = [];
        foreach (preg_split('/\R{2,}/u', $notes) ?: [] as $section) {
            [$label, $value] = array_pad(explode(': ', $section, 2), 2, '');
            if (in_array($label, ['Pricing status', 'Billable distance', 'Additional drop count'], true)) {
                continue;
            }
            if (! in_array($label, ['Initial estimated amount', 'Freight', 'Fuel adjustment', 'Additional drop fee', 'VAT'], true)) {
                break;
            }
            if (preg_match('/\APHP (-?\d{1,9})\.(\d{2})\z/', $value, $match)) {
                $amounts[$label] = ((int) $match[1] * 100) + (str_starts_with($match[1], '-') ? -1 : 1) * (int) $match[2];
            }
        }

        return $amounts;
    }
}
