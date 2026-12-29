<?php

declare(strict_types=1);

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Models\Invoice;

final class SafeexpressCharges
{
    private const INCLUDED_DROPS = 3;

    private const EXTRA_DROP_CENTS = 35_000;

    public function __construct(private readonly TaxService $tax) {}

    // Preview on a copy. At billing or first payment the caller saves the same breakdown.
    public function preview(Invoice $invoice): Invoice
    {
        $copy = clone $invoice;
        $this->apply($copy, preview: true);

        return $copy;
    }

    public function apply(Invoice $invoice, bool $preview = false): void
    {
        // Older snapshots have only demurrage. Never add new charges to those invoices.
        if ($invoice->demurrage !== null || $invoice->drop_charge !== null
            || $invoice->tripBillingStatus() !== 'pending' || ! $invoice->customer?->isSafeexpress()) {
            return;
        }

        $log = $invoice->trip?->deliveryLog;
        $minutes = (int) $log?->demurrage_minutes;
        $hourly = $invoice->customer->demurrage_hourly_cents;
        abort_if(! $preview && $minutes > 0 && $hourly === null, 422, "Set the Safeexpress hourly demurrage fee before billing {$invoice->number}.");
        $invoice->demurrage = [
            'minutes' => $minutes, 'hourly_cents' => $hourly,
            ...$this->add($invoice, TaxService::roundDiv($minutes * (int) $hourly, 60)),
        ];

        $extra = max(0, (int) $log?->drop_count - self::INCLUDED_DROPS);
        $invoice->drop_charge = [
            'count' => $log?->drop_count, 'extra' => $extra, 'rate_cents' => self::EXTRA_DROP_CENTS,
            ...$this->add($invoice, $extra * self::EXTRA_DROP_CENTS),
        ];
    }

    private function add(Invoice $invoice, int $charge): array
    {
        $tax = $this->tax->atRates($charge, (int) $invoice->vat_rate_bp, (int) $invoice->withholding_rate_bp, deferVat: true);
        $invoice->net_amount_cents = ($invoice->net_amount_cents ?? ($invoice->amount_cents - $invoice->vat_cents)) + $tax->net_cents;
        $invoice->vat_cents += $tax->vat_cents;
        $invoice->amount_cents += $tax->grossCents();
        $invoice->withholding_cents += $tax->withholding_cents;

        return [
            'charge_cents' => $charge, 'net_cents' => $tax->net_cents,
            'vat_cents' => $tax->vat_cents, 'withholding_cents' => $tax->withholding_cents,
        ];
    }

    public function remove(Invoice $invoice): void
    {
        foreach (['demurrage', 'drop_charge'] as $field) {
            $charge = $invoice->{$field};
            if ($charge === null) {
                continue;
            }

            $invoice->net_amount_cents -= $charge['net_cents'];
            $invoice->vat_cents -= $charge['vat_cents'];
            $invoice->amount_cents -= $charge['net_cents'] + $charge['vat_cents'];
            $invoice->withholding_cents -= $charge['withholding_cents'];
            $invoice->{$field} = null;
        }
    }
}
