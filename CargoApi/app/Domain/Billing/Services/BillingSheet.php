<?php

declare(strict_types=1);

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Tenancy\Support\Tenant;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as Document;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class BillingSheet
{
    private const SHEET_DEDUCTION_PERCENT = 2;

    public function __construct(private readonly TripGrid $grid, private readonly TaxService $tax, private readonly SafeexpressTripCharges $tripCharges) {}

    /** @param Collection<int, Invoice> $invoices */
    public function download(Collection $invoices): Response
    {
        $numbers = $invoices->map(fn (Invoice $invoice): string => $invoice->billing_number ?? $invoice->number)
            ->uniqueStrict()->sort(SORT_NATURAL);
        $first = Str::slug($numbers->first());
        $filename = $numbers->count() === 1
            ? "billing-invoice-{$first}.pdf"
            : "billing-invoices-{$first}-to-".Str::slug($numbers->last()).'.pdf';

        return $this->document($this->html($invoices))->download($filename);
    }

    /** @param Collection<int, Invoice> $invoices */
    public function html(Collection $invoices): string
    {
        return view('pdf.billing-sheet', $this->data($invoices))->render();
    }

    public function document(string $html): Document
    {
        return Pdf::loadHTML($html)->setPaper('a3', 'landscape');
    }

    /** @param Collection<int, Invoice> $invoices */
    public function data(Collection $invoices): array
    {
        $invoices->loadMissing([
            'customer:id,name,address,tin,demurrage_hourly_cents', 'trip.deliveryLog:id,trip_id,delivered_at,fuel_paid_by_owner,demurrage_minutes,dispatch_slip_number,drop_count',
            'trip.truckCategory:id,name', 'trip.vehicle.truckCategory:id,name', 'trip.truckerVehicle.category:id,name',
            'trip.vehicle:id,plate,truck_size_id,truck_category_id', 'trip.vehicle.size:id,cbm',
            'trip.truckerVehicle:id,plate,truck_size_id,truck_category_id', 'trip.truckerVehicle.size:id,cbm',
            'trip.pricingZone:id,code', 'trip.additionalZone:id,code', 'trip.truckSize:id,cbm',
            'trip.customerRate:id,zone_rate',
        ]);

        $storeNumbers = $this->grid->storeNumbers($invoices->pluck('trip')->filter());

        $sections = $invoices->map(function (Invoice $invoice) use ($storeNumbers): array {
            $invoice = clone $invoice;
            $this->tripCharges->apply($invoice, preview: true);
            $trip = $invoice->trip;
            $cutoff = BillingCutoff::forInvoice($invoice);
            abort_if($trip === null || $cutoff === null, 422, "{$invoice->number} has no trip date for the billing sheet.");

            $date = $trip->deliveryLog?->delivered_at ?? $trip->scheduled_at;
            $date = $date->copy()->setTimezone(BillingCutoff::TIMEZONE)->toDateString();
            $pending = $invoice->tripBillingStatus() === 'pending';

            return [
                'key' => ($pending ? 'pending:' : '').BillingCutoff::sheetGroupKey($invoice),
                'pending' => $pending,
                'cutoff' => $cutoff,
                'invoice' => $invoice,
                'date' => $date,
                'billed_date' => $invoice->billed_at?->copy()->setTimezone(BillingCutoff::TIMEZONE)->toDateString(),
                ...$this->grid->row($trip, $storeNumbers),
                'truck_type' => $trip->truckCategory?->name ?? $trip->truckerVehicle?->category?->name ?? $trip->vehicle?->truckCategory?->name,
                'rate_cents' => $invoice->net_amount_cents ?? ($invoice->amount_cents - $invoice->vat_cents),
            ];
        })->sortBy([['date', 'asc'], ['reference', 'asc']])->groupBy('key')->values()
            ->map(function ($rows): array {
                $subtotal = (int) $rows->sum('rate_cents');
                $savedVat = (int) $rows->sum('invoice.vat_cents');
                $vat = $rows->first()['pending'] ? array_sum($this->tax->tripInvoiceVat($rows->pluck('invoice'))) : $savedVat;
                $total = (int) $rows->sum('invoice.amount_cents') + $vat - $savedVat;
                $deduction = TaxService::roundDiv($subtotal * self::SHEET_DEDUCTION_PERCENT, 100);

                return [
                    'rows' => $rows,
                    'drop_cents' => $rows->sum('invoice.drop_charge.net_cents'),
                    'total_drops' => $rows->sum('invoice.drop_charge.count'),
                    'charged_drops' => $rows->sum('invoice.drop_charge.charged'),
                    'demurrage_minutes' => $rows->sum('invoice.demurrage.minutes'),
                    'demurrage_cents' => $rows->sum('invoice.demurrage.net_cents'),
                    'subtotal_cents' => $subtotal,
                    'vat_cents' => $vat,
                    'total_cents' => $total,
                    'deduction_percent' => self::SHEET_DEDUCTION_PERCENT,
                    'deduction_cents' => $deduction,
                    'due_cents' => max(0, $total - $deduction),
                ];
            });

        return [
            'issuer' => app(Tenant::class)->company(),
            'sections' => $sections,
        ];
    }
}
