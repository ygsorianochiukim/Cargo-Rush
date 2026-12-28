<?php

declare(strict_types=1);

namespace App\Domain\Billing\Services;

use App\Domain\Billing\DTO\TaxBreakdown;
use App\Domain\Billing\Models\Invoice;

final class SafeexpressTripCharges
{
    public function __construct(private readonly TaxService $tax) {}

    // Preview on a copy. At billing or first payment the caller saves the same breakdown.
    public function apply(Invoice $invoice, bool $preview = false): void
    {
        if ($invoice->demurrage !== null || $invoice->tripBillingStatus() !== 'pending' || ! $invoice->customer?->isSafeexpress()) {
            return;
        }

        $minutes = (int) $invoice->trip?->deliveryLog?->demurrage_minutes;
        $hourly = $invoice->customer->demurrage_hourly_cents;
        abort_if(! $preview && $minutes > 0 && $hourly === null, 422, "Set the Safeexpress hourly demurrage fee before billing {$invoice->number}.");
        $charge = TaxService::roundDiv($minutes * (int) $hourly, 60);
        $tax = $this->tax->atRates($charge, (int) $invoice->vat_rate_bp, (int) $invoice->withholding_rate_bp, deferVat: true);

        $this->add($invoice, 'demurrage', [
            'minutes' => $minutes, 'hourly_cents' => $hourly, 'charge_cents' => $charge,
        ], $tax);

        $drops = $invoice->dropChargeDetails();
        $this->add($invoice, 'drop_charge', $drops, $this->tax->atRates($drops['charge_cents'], (int) $invoice->vat_rate_bp, (int) $invoice->withholding_rate_bp, deferVat: true));
    }

    private function add(Invoice $invoice, string $field, array $details, TaxBreakdown $tax): void
    {
        $invoice->$field = $details + [
            'net_cents' => $tax->net_cents, 'vat_cents' => $tax->vat_cents, 'withholding_cents' => $tax->withholding_cents,
        ];
        $invoice->net_amount_cents = ($invoice->net_amount_cents ?? ($invoice->amount_cents - $invoice->vat_cents)) + $tax->net_cents;
        $invoice->vat_cents += $tax->vat_cents;
        $invoice->amount_cents += $tax->grossCents();
        $invoice->withholding_cents += $tax->withholding_cents;
    }

    public function remove(Invoice $invoice): void
    {
        foreach (['demurrage', 'drop_charge'] as $field) {
            $charge = $invoice->$field;
            if ($charge === null) {
                continue;
            }

            $invoice->net_amount_cents -= $charge['net_cents'];
            $invoice->vat_cents -= $charge['vat_cents'];
            $invoice->amount_cents -= $charge['net_cents'] + $charge['vat_cents'];
            $invoice->withholding_cents -= $charge['withholding_cents'];
            $invoice->$field = null;
        }
    }
}
