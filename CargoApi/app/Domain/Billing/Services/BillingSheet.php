<?php

declare(strict_types=1);

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trip\Models\DeliveryStore;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as Document;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class BillingSheet
{
    private const SHEET_DEDUCTION_PERCENT = 2;

    public function __construct(private readonly PricingService $pricing, private readonly TaxService $tax) {}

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
            'customer:id,name,address,tin', 'trip.deliveryLog:id,trip_id,delivered_at,fuel_paid_by_owner',
            'trip.vehicle:id,plate,truck_size_id', 'trip.vehicle.size:id,cbm',
            'trip.truckerVehicle:id,plate,truck_size_id', 'trip.truckerVehicle.size:id,cbm',
            'trip.pricingZone:id,code', 'trip.truckSize:id,cbm',
        ]);

        $unlabelledStores = $invoices->filter(fn (Invoice $invoice): bool => ($invoice->trip?->trip_type ?? 'normal') === 'normal')
            ->flatMap(fn (Invoice $invoice) => $invoice->trip?->delivery_stops ?? [])
            ->filter(fn (array $stop): bool => ($stop['store_number'] ?? '') === '')
            ->pluck('store_id')->filter()->unique()->values();
        $storeNumbers = $unlabelledStores->isEmpty() ? collect() : DeliveryStore::query()
            ->whereKey($unlabelledStores->all())->whereNotNull('store_number')->pluck('store_number', 'id');

        $sections = $invoices->map(function (Invoice $invoice) use ($storeNumbers): array {
            $trip = $invoice->trip;
            $cutoff = BillingCutoff::forInvoice($invoice);
            abort_if($trip === null || $cutoff === null, 422, "{$invoice->number} has no trip date for the billing sheet.");

            $date = $trip->deliveryLog?->delivered_at ?? $trip->scheduled_at;
            $date = $date->copy()->setTimezone(BillingCutoff::TIMEZONE)->toDateString();
            $type = match ($trip->trip_type) {
                'stock_transfer' => 'Stock transfer',
                'special' => 'Special trip',
                default => null,
            };
            $cbm = $trip->truckSize?->cbm ?? $trip->truckerVehicle?->size?->cbm ?? $trip->vehicle?->size?->cbm
                ?? ($trip->trip_type === 'stock_transfer' ? 28 : $this->pricing->cardCbm());
            $pending = $invoice->tripBillingStatus() === 'pending';

            return [
                'key' => ($pending ? 'pending:' : '').BillingCutoff::sheetGroupKey($invoice),
                'pending' => $pending,
                'cutoff' => $cutoff,
                'invoice' => $invoice,
                'date' => $date,
                'billed_date' => $invoice->billed_at?->copy()->setTimezone(BillingCutoff::TIMEZONE)->toDateString(),
                'plate' => $trip->truckerVehicle?->plate ?? $trip->vehicle?->plate,
                'destination' => match ($trip->trip_type) {
                    'stock_transfer' => 'STOCK TRANSFER',
                    'special' => mb_strtoupper(implode(' - ', array_filter([$trip->destination, $trip->warehouse_name], filled(...)))),
                    default => $trip->destination,
                },
                'store_description' => match ($trip->trip_type) {
                    'stock_transfer' => mb_strtoupper(implode(' TO ', array_filter([$trip->origin, $trip->destination], filled(...)))),
                    'special' => 'SPECIAL TRIP',
                    default => null,
                },
                'stores' => array_map(static fn (array $stop): string => ($stop['store_number'] ?? '') !== ''
                    ? $stop['store_number']
                    : ($storeNumbers->get($stop['store_id'] ?? '') ?? $stop['name']), $type === null ? ($trip->delivery_stops ?? []) : []),
                'rate_cents' => $invoice->net_amount_cents ?? ($invoice->amount_cents - $invoice->vat_cents),
                'zone' => $trip->trip_type === 'stock_transfer' ? null : $trip->pricingZone?->code,
                'size' => "{$cbm} CBM",
                'reference' => $trip->reference,
                'fuel_paid_by_owner' => (bool) $trip->deliveryLog?->fuel_paid_by_owner,
                'type' => $type,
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
