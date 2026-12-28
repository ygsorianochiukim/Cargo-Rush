<?php

declare(strict_types=1);

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Models\BillingFuelReview;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Trip\Models\Trip;
use App\Domain\Trip\Services\TripService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BillingFuel
{
    public function __construct(private readonly PricingService $pricing, private readonly TripService $trips) {}

    public function cutoff(string $date, ?string $customerId = null): array
    {
        return BillingCutoff::forAccount($date, $customerId);
    }

    public function invoices(array $cutoff): Builder
    {
        return BillingCutoff::receivables($cutoff)->whereNull('billed_at')
            ->whereIn('status', [StatusValue::Pending->value, StatusValue::Overdue->value])
            ->whereDoesntHave('allocations');
    }

    /** @param array<string, mixed> $attributes */
    public function submitFromBilling(array $attributes, bool $applyImmediately): BillingFuelReview
    {
        return DB::transaction(function () use ($attributes, $applyImmediately): BillingFuelReview {
            $review = BillingFuelReview::query()->create($attributes);

            return $applyImmediately
                ? $this->approve($review, $review->uploaded_by, $review->rows)
                : $review;
        }, 3);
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

            return $this->approve($review, $userId, $rows ?? $review->rows);
        }, 3);
    }

    private function approve(BillingFuelReview $review, ?int $userId, array $rows): BillingFuelReview
    {
        $review->update([
            'status' => 'approved', 'approved_by' => $userId, 'approved_at' => now(),
            'rows' => $rows,
        ]);

        $this->applyToCutoff($this->cutoff($review->cutoff_start, $review->customer_id), [$review], $review->customer_id);

        return $review->loadCount('changes');
    }

    public function reapply(string $cutoffStart, ?string $customerId = null): int
    {
        return DB::transaction(function () use ($cutoffStart, $customerId): int {
            $cutoff = $this->cutoff($cutoffStart, $customerId);
            $approved = $this->approved($cutoff['start'], $customerId)->lockForUpdate()->get();

            return $approved->isEmpty() ? 0 : $this->applyToCutoff($cutoff, $approved, $customerId);
        }, 3);
    }

    public function beforeBilling(Invoice $invoice): void
    {
        $cutoff = BillingCutoff::forInvoice($invoice);
        if ($cutoff === null) {
            return;
        }

        $own = $this->customerReviews($cutoff['start'])->where('customer_id', $invoice->customer_id)->exists();
        $customerId = $own ? $invoice->customer_id : null;
        // Company-wide fuel uploads follow the company calendar.
        $start = $own ? $cutoff['start'] : $this->cutoff(BillingCutoff::tripDay($invoice->trip))['start'];
        $reviews = BillingFuelReview::query()->where('customer_id', $customerId)->where('cutoff_start', $start);
        abort_if($reviews->where('status', 'pending')->exists(), 422, 'Review or dismiss the uploaded fuel prices for this cutoff before marking it billed.');
        $approved = $this->approved($start, $customerId)->get();
        if ($approved->isNotEmpty()) {
            $this->apply($invoice, $approved);
        }
    }

    private function customerReviews(string $cutoffStart): Builder
    {
        return BillingFuelReview::query()->where('cutoff_start', $cutoffStart)
            ->whereNotNull('customer_id')->whereIn('status', ['pending', 'approved']);
    }

    private function approved(string $cutoffStart, ?string $customerId): Builder
    {
        return BillingFuelReview::query()->where('customer_id', $customerId)->where('cutoff_start', $cutoffStart)->where('status', 'approved')
            ->latest('approved_at')->latest('id');
    }

    /** @param iterable<BillingFuelReview> $reviews */
    private function applyToCutoff(array $cutoff, iterable $reviews, ?string $customerId): int
    {
        $changed = 0;
        $invoices = $this->invoices($cutoff);
        if ($customerId !== null) {
            $invoices->where('customer_id', $customerId);
        }
        $invoices->with(['customer:id,name', 'trip.deliveryLog'])->lockForUpdate()->chunkById(100, function ($invoices) use ($reviews, $customerId, &$changed): void {
            foreach ($invoices as $invoice) {
                if ($customerId === null) {
                    $period = BillingCutoff::forInvoice($invoice);
                    if ($period && $this->customerReviews($period['start'])->where('customer_id', $invoice->customer_id)->exists()) {
                        continue;
                    }
                }
                $changed += (int) $this->apply($invoice, $reviews);
            }
        });

        return $changed;
    }

    /** @param iterable<BillingFuelReview> $reviews */
    private function apply(Invoice $invoice, iterable $reviews): bool
    {
        if ($invoice->tripBillingStatus() !== 'pending' || $invoice->paidCents() > 0) {
            return false;
        }

        $trip = Trip::query()->lockForUpdate()->find($invoice->trip_id);
        if ($trip === null || ! $trip->isBilled() || $trip->isManuallyPriced() || $trip->price_cents === null
            || $trip->pricing_source === PricingService::STOCK_TRANSFER_SOURCE
            || $invoice->customer_id !== $trip->customer_id || $invoice->taxBaseCents() !== $trip->price_cents) {
            return false;
        }

        $day = BillingCutoff::tripDay($trip);
        if ($day === null) {
            return false;
        }

        foreach ($reviews as $review) {
            $row = collect($review->rows)->firstWhere('date', $day);
            if ($row !== null) {
                return $this->applyRate($invoice, $trip, $review, $day, (int) $row['cdo_cents']);
            }
        }

        return false;
    }

    private function applyRate(Invoice $invoice, Trip $trip, BillingFuelReview $review, string $day, int $diesel): bool
    {
        $quote = $trip->pricing_source === PricingService::CUSTOMER_RATE_SOURCE
            ? $this->pricing->customerZoneFuelQuote($trip, $diesel)
            : $this->pricing->breakdown($trip, $diesel);
        if ($quote === null || $quote->source === PricingService::STOCK_TRANSFER_SOURCE || $quote->cents === null || $quote->cents <= 0) {
            return false;
        }

        if ($quote->cents === $trip->price_cents) {
            $trip->forceFill($quote->traceColumns());
            if ($trip->isDirty()) {
                $trip->save();
            }

            return false;
        }

        $previous = $trip->price_cents;
        $previousInvoice = $invoice->amount_cents;
        $this->trips->applyBillingFuelQuote($trip, $quote);
        $invoice->refresh();
        $review->changes()->create([
            'invoice_id' => $invoice->id, 'invoice_number' => $invoice->number, 'trip_reference' => $trip->reference,
            'trip_date' => $day, 'market' => 'cdo', 'diesel_cents' => $diesel,
            'previous_trip_price_cents' => $previous, 'new_trip_price_cents' => $quote->cents,
            'previous_invoice_cents' => $previousInvoice, 'new_invoice_cents' => $invoice->amount_cents,
        ]);

        return true;
    }

    public function checkRows(array $rows, array $cutoff, ?string $customerId = null): void
    {
        foreach ($rows as $row) {
            if ($row['date'] < $cutoff['start'] || $row['date'] > $cutoff['end']) {
                $actual = $this->cutoff($row['date'], $customerId);
                throw ValidationException::withMessages([
                    'rows' => "The fuel date {$row['date']} falls outside the selected cutoff. Select {$actual['start']} to {$actual['end']} or submit one cutoff at a time.",
                ]);
            }
        }
    }
}
