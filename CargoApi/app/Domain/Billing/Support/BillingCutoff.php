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

    private const CDO_YEAR_END = '2026-12-31';

    private const CDO_RESTART = '2027-01-01';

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

        return $date === null ? null : self::forCustomer($date, $invoice->customer);
    }

    /** @return array{start: string, end: string, billing_from: string, billing_to: string, payment_target: string}|null */
    public static function forTrip(Trip $trip): ?array
    {
        $date = $trip->deliveryLog?->delivered_at ?? $trip->scheduled_at;

        return $date === null ? null : self::forCustomer($date, $trip->customer);
    }

    public static function tripDay(Trip $trip): ?string
    {
        $date = $trip->deliveryLog?->delivered_at ?? $trip->scheduled_at;

        return $date?->copy()->setTimezone(self::TIMEZONE)->toDateString();
    }

    public static function forCustomer(CarbonInterface $date, ?Customer $customer): array
    {
        return self::forDate($date, $customer?->isSafeexpress() ?? false, $customer?->isCdiCdo() ?? false);
    }

    public static function forCalendar(CarbonInterface $date, string $calendar): array
    {
        return self::forDate($date, weekly: $calendar === 'weekly', cdiCdo: $calendar === 'cdo');
    }

    /** @return array<string, list<string>> */
    public static function calendars(): array
    {
        $calendars = ['regular' => []];
        foreach (Customer::query()->get(['id', 'name']) as $customer) {
            if ($customer->isSafeexpress()) {
                $calendars['weekly'][] = $customer->id;
            } elseif ($customer->isCdiCdo()) {
                $calendars['cdo'][] = $customer->id;
            }
        }

        return $calendars;
    }

    /** Apply the same customer boundaries to combined downloads and reminders. */
    public static function calendarInvoices(array $cutoff, string $calendar, array $calendars): ?Builder
    {
        if ($calendar === 'cdo' && $cutoff['end'] !== self::CDO_YEAR_END && $cutoff['start'] !== self::CDO_RESTART) {
            return null; // Outside the one split period, CDO is included in regular billing.
        }

        $query = self::receivables($cutoff);
        if ($calendar !== 'regular') {
            return $query->whereIn('customer_id', $calendars[$calendar]);
        }

        $exclude = $calendars['weekly'] ?? [];
        if (self::spansCdoYearEnd($cutoff['start'], $cutoff['end'])) {
            $exclude = [...$exclude, ...($calendars['cdo'] ?? [])];
        }

        return $query->when($exclude, fn ($query) => $query->where(fn ($customers) => $customers
            ->whereNull('customer_id')->orWhereNotIn('customer_id', $exclude)));
    }

    private static function spansCdoYearEnd(string $start, string $end): bool
    {
        return $start <= self::CDO_YEAR_END && $end >= self::CDO_RESTART;
    }

    public static function forAccount(string $date, ?string $customerId): array
    {
        $customer = $customerId === null ? null : Customer::find($customerId);

        return self::forCustomer(CarbonImmutable::parse($date, self::TIMEZONE), $customer);
    }

    /** @return array{start: string, end: string, billing_from: string, billing_to: string, payment_target: string} */
    public static function forDate(CarbonInterface $date, bool $weekly = false, bool $cdiCdo = false): array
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
        } elseif ($cdiCdo && self::spansCdoYearEnd($start->toDateString(), $end->toDateString())) {
            // Split only this year-end. Both sheets retain the original payment target.
            if ($day->toDateString() <= self::CDO_YEAR_END) {
                $end = CarbonImmutable::parse(self::CDO_YEAR_END, self::TIMEZONE);
            } else {
                $start = CarbonImmutable::parse(self::CDO_RESTART, self::TIMEZONE);
            }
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
