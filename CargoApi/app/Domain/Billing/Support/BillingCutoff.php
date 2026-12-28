<?php

declare(strict_types=1);

namespace App\Domain\Billing\Support;

use App\Domain\Billing\Models\Invoice;
use App\Domain\Customer\Models\Customer;
use App\Domain\Shared\Enums\InvoiceDirection;
use App\Domain\Trip\Models\Trip;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

class BillingCutoff
{
    public const TIMEZONE = 'Asia/Manila';

    /** @return Builder<Invoice> */
    public static function receivables(array $cutoff): Builder
    {
        $from = CarbonImmutable::parse($cutoff['start'], self::TIMEZONE)->utc();
        $until = CarbonImmutable::parse($cutoff['end'], self::TIMEZONE)->addDay()->utc();

        return Invoice::query()->where('direction', InvoiceDirection::Receivable->value)
            ->whereHas('trip', fn ($trip) => $trip->where(fn ($dates) => $dates
                ->whereHas('deliveryLog', fn ($log) => $log->where('delivered_at', '>=', $from)->where('delivered_at', '<', $until))
                ->orWhere(fn ($fallback) => $fallback
                    ->whereDoesntHave('deliveryLog', fn ($log) => $log->whereNotNull('delivered_at'))
                    ->where('scheduled_at', '>=', $from)->where('scheduled_at', '<', $until))));
    }

    public static function sheetGroupKey(Invoice $invoice): string
    {
        $cutoff = self::forInvoice($invoice);

        return $cutoff === null || $invoice->customer_id === null
            ? $invoice->id
            : implode('|', [$invoice->customer_id, $cutoff['start'], $invoice->currency, $invoice->billing_number]);
    }

    /** @return array{start: string, end: string, billing_from: string, billing_to: string, payment_target: string}|null */
    public static function forInvoice(Invoice $invoice): ?array
    {
        if ($invoice->direction !== InvoiceDirection::Receivable || $invoice->trip === null) {
            return null;
        }

        $date = $invoice->trip->deliveryLog?->delivered_at ?? $invoice->trip->scheduled_at;

        return $date === null ? null : self::forDate($date, $invoice->customer?->isSafeexpress() ?? false);
    }

    /** @return array{start: string, end: string, billing_from: string, billing_to: string, payment_target: string}|null */
    public static function forTrip(Trip $trip): ?array
    {
        $date = $trip->deliveryLog?->delivered_at ?? $trip->scheduled_at;

        return $date === null ? null : self::forDate($date, $trip->customer?->isSafeexpress() ?? false);
    }

    public static function tripDay(Trip $trip): ?string
    {
        $date = $trip->deliveryLog?->delivered_at ?? $trip->scheduled_at;

        return $date?->copy()->setTimezone(self::TIMEZONE)->toDateString();
    }

    public static function weeklyCustomerIds(): array
    {
        return Customer::query()->get(['id', 'name'])->filter->isSafeexpress()->modelKeys();
    }

    public static function forAccount(string $date, ?string $customerId): array
    {
        $customer = $customerId === null ? null : Customer::find($customerId);

        return self::forDate(CarbonImmutable::parse($date, self::TIMEZONE), $customer?->isSafeexpress() ?? false);
    }

    /** @return array{start: string, end: string, billing_from: string, billing_to: string, payment_target: string} */
    public static function forDate(CarbonInterface $date, bool $weekly = false): array
    {
        $day = CarbonImmutable::instance($date)->setTimezone(self::TIMEZONE)->startOfDay();
        // Use the existing payment calendar for the day the trip cutoff closes.
        $day = $weekly ? $day->endOfWeek(CarbonInterface::TUESDAY)->startOfDay() : $day;
        $month = $day->startOfMonth();

        [$start, $end] = match (true) {
            $day->day <= 5 => [$month->subMonth()->day(26), $month->day(5)],
            $day->day <= 15 => [$month->day(6), $month->day(15)],
            $day->day <= 25 => [$month->day(16), $month->day(25)],
            default => [$month->day(26), $month->addMonth()->day(5)],
        };

        $paymentDate = match ($end->day) {
            5 => $end->day(19),
            15 => $end->day(min(29, $end->daysInMonth)),
            25 => $end->startOfMonth()->addMonth()->day(9),
        };

        if ($weekly) {
            $end = $day;
            $start = $end->subDays(6);
        }

        return [
            'start' => $start->toDateString(),
            'end' => $end->toDateString(),
            'billing_from' => $end->addDays(2)->toDateString(),
            'billing_to' => $end->addDays(3)->toDateString(),
            'payment_target' => $paymentDate->toDateString(),
        ];
    }
}
