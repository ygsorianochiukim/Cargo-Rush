<?php

declare(strict_types=1);

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Models\BillingFuelReview;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Shared\Enums\InvoiceDirection;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Trip\Models\Trip;
use App\Domain\Trip\Services\TripService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BillingFuel
{
    public function __construct(private readonly PricingService $pricing, private readonly TripService $trips) {}

    public function cutoff(string $date): array
    {
        return BillingCutoff::forDate(CarbonImmutable::parse($date, BillingCutoff::TIMEZONE));
    }

    public function invoices(array $cutoff): Builder
    {
        $from = CarbonImmutable::parse($cutoff['start'], BillingCutoff::TIMEZONE)->utc();
        $until = CarbonImmutable::parse($cutoff['end'], BillingCutoff::TIMEZONE)->addDay()->utc();

        return Invoice::query()->where('direction', InvoiceDirection::Receivable->value)->whereNull('billed_at')
            ->whereIn('status', [StatusValue::Pending->value, StatusValue::Overdue->value])
            ->whereDoesntHave('allocations')
            ->whereHas('trip', fn ($trip) => $trip->where(fn ($dates) => $dates
                ->whereHas('deliveryLog', fn ($log) => $log->where('delivered_at', '>=', $from)->where('delivered_at', '<', $until))
                ->orWhere(fn ($fallback) => $fallback
                    ->whereDoesntHave('deliveryLog', fn ($log) => $log->whereNotNull('delivered_at'))
                    ->where('scheduled_at', '>=', $from)->where('scheduled_at', '<', $until))));
    }

    public function resolve(BillingFuelReview $review, string $action, ?int $userId, ?array $rows): BillingFuelReview
    {
        return DB::transaction(function () use ($review, $action, $userId, $rows): BillingFuelReview {
            $review = BillingFuelReview::query()->lockForUpdate()->findOrFail($review->id);
            abort_unless($review->status === 'pending', 409, 'This fuel review has already been resolved.');

            if ($action === 'dismiss') {
                $review->update(['status' => 'dismissed']);

                return $review;
            }

            $review->update([
                'status' => 'approved', 'approved_by' => $userId, 'approved_at' => now(),
                'rows' => $rows ?? $review->rows,
            ]);

            $this->invoices($this->cutoff($review->cutoff_start))->lockForUpdate()->chunkById(100, function ($invoices) use ($review): void {
                foreach ($invoices as $invoice) {
                    $this->apply($invoice, [$review]);
                }
            });

            return $review->loadCount('changes');
        }, 3);
    }

    public function beforeBilling(Invoice $invoice): void
    {
        $cutoff = BillingCutoff::forInvoice($invoice);
        if ($cutoff === null) {
            return;
        }

        $reviews = BillingFuelReview::query()->where('cutoff_start', $cutoff['start']);
        abort_if((clone $reviews)->where('status', 'pending')->exists(), 422, 'Review or dismiss the uploaded fuel prices for this cutoff before marking it billed.');
        $approved = $reviews->where('status', 'approved')->latest('approved_at')->latest('id')->get();
        if ($approved->isNotEmpty()) {
            $this->apply($invoice, $approved);
        }
    }

    /** @param iterable<BillingFuelReview> $reviews */
    private function apply(Invoice $invoice, iterable $reviews): void
    {
        if ($invoice->tripBillingStatus() !== 'pending' || $invoice->paidCents() > 0) {
            return;
        }

        $trip = Trip::query()->lockForUpdate()->find($invoice->trip_id);
        if ($trip === null || ! $trip->isBilled() || $trip->isManuallyPriced() || $trip->price_cents === null
            || $trip->pricing_source === PricingService::STOCK_TRANSFER_SOURCE
            || $invoice->customer_id !== $trip->customer_id || $invoice->taxBaseCents() !== $trip->price_cents) {
            return;
        }

        $cdo = preg_match('/\b(?:cdo|cagayan\s+de\s+oro)\b/i', $trip->origin) === 1;
        $butuan = preg_match('/\bbutuan\b/i', $trip->origin) === 1;
        $market = $cdo === $butuan ? null : ($cdo ? 'cdo' : 'butuan');
        $day = BillingCutoff::tripDay($trip);
        if ($market === null || $day === null) {
            return;
        }

        foreach ($reviews as $review) {
            $row = collect($review->rows)->firstWhere('date', $day);
            if ($row !== null) {
                $this->applyRate($invoice, $trip, $review, $day, $market, (int) $row[$market.'_cents']);

                return;
            }
        }
    }

    private function applyRate(Invoice $invoice, Trip $trip, BillingFuelReview $review, string $day, string $market, int $diesel): void
    {
        $quote = $this->pricing->breakdown($trip, $diesel);
        if ($quote->source === PricingService::STOCK_TRANSFER_SOURCE || $quote->cents === null || $quote->cents <= 0 || $quote->cents === $trip->price_cents) {
            return;
        }

        $previous = $trip->price_cents;
        $previousInvoice = $invoice->amount_cents;
        $this->trips->applyBillingFuelQuote($trip, $quote);
        $invoice->refresh();
        $review->changes()->create([
            'invoice_id' => $invoice->id, 'invoice_number' => $invoice->number, 'trip_reference' => $trip->reference,
            'trip_date' => $day, 'market' => $market, 'diesel_cents' => $diesel,
            'previous_trip_price_cents' => $previous, 'new_trip_price_cents' => $quote->cents,
            'previous_invoice_cents' => $previousInvoice, 'new_invoice_cents' => $invoice->amount_cents,
        ]);
    }

    public function checkRows(array $rows, array $cutoff): void
    {
        foreach ($rows as $row) {
            if ($row['date'] < $cutoff['start'] || $row['date'] > $cutoff['end']) {
                throw ValidationException::withMessages(['rows' => "The fuel date {$row['date']} falls outside this billing cutoff."]);
            }
        }
    }
}
