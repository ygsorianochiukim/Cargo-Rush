<?php

declare(strict_types=1);

namespace App\Domain\Billing\Resources;

use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/** @mixin Invoice */
class InvoiceResource extends ApiResource
{
    public function toArray(Request $request): array
    {
        $trip = $this->trip;
        $safeexpress = $trip !== null && $this->customer?->isSafeexpress();
        $zone = $trip?->pricingZone;
        $band = $zone === null ? ($trip?->customerRate?->zone_rate['band'] ?? null) : null;
        $code = $zone?->code ?? $band['code'] ?? null;
        $name = $zone?->name ?? $band['name'] ?? '';
        // A replaced rate card can leave only the booked "code · distance band" label.
        if ($code === null && preg_match('/\A([^·]+?)\s*·\s*\d+(?:\s*[–-]\s*\d+\s+km|\s+km and beyond)(?:\s*·|\z)/u', $trip?->customer_rate_label ?? '', $match)) {
            $code = trim($match[1]);
        }

        return [
            'id' => $this->id,
            'number' => $this->number,
            'billing_number' => $this->billing_number,
            'customer' => $this->counterparty(),
            'customer_id' => $this->customer_id,
            'payee' => $this->payee,
            'issued_at' => $this->issued_at?->toDateString(),
            'due_at' => $this->due_at?->toDateString(),

            'net_amount_cents' => $this->net_amount_cents,
            'vat_cents' => $this->vat_cents,
            'amount_cents' => $this->amount_cents,

            'taxable_base_cents' => $this->taxBaseCents(),
            'withholding_cents' => $this->withholding_cents,
            'due_cents' => $this->dueCents(),

            'paid_cents' => $this->paidCents(),
            'balance_cents' => $this->balanceCents(),

            'vat_rate_bp' => $this->vat_rate_bp,
            'withholding_rate_bp' => $this->withholding_rate_bp,
            'vat_treatment' => $this->vat_treatment?->value,
            'vat_label' => $this->vat_treatment?->label(),

            'currency' => $this->currency,
            'trip_id' => $this->trip_id,
            'trip_reference' => $trip?->reference,
            'dispatch_slip_number' => $this->when($safeexpress, fn () => $trip->deliveryLog?->dispatch_slip_number),
            'drop_count' => $this->when($safeexpress, $this->drop_charge['count'] ?? null),
            'drop_fee_cents' => $this->when($safeexpress, $this->drop_charge['charge_cents'] ?? 0),
            'stripping_box_count' => $this->when($safeexpress, $this->stripping_charge['boxes'] ?? null),
            'stripping_rate_cents' => $this->when($safeexpress, $this->stripping_charge['rate_cents'] ?? null),
            'stripping_fee_cents' => $this->when($safeexpress, $this->stripping_charge['charge_cents'] ?? 0),
            'trip_zone' => $code === null ? null : ['code' => $code, 'name' => $name],
            'trip_diesel_price_cents' => $trip?->diesel_price_cents,
            'trip_fuel_paid_by_owner' => (bool) $trip?->deliveryLog?->fuel_paid_by_owner,
            'billing_cutoff' => BillingCutoff::forInvoice($this->resource),
            'billing_status' => $this->tripBillingStatus(),
            'direction' => $this->direction->value,
            'status' => $this->status->value,
            'paid_at' => $this->iso($this->paid_at),

            ...$this->stamps(),
        ];
    }
}
