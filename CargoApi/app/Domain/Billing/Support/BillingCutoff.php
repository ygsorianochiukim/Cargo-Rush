<?php

declare(strict_types=1);

namespace App\Domain\Billing\Support;

use App\Domain\Billing\Models\Invoice;
use App\Domain\Shared\Enums\InvoiceDirection;
use App\Domain\Trip\Models\Trip;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

class BillingCutoff
{
    public const TIMEZONE = 'Asia/Manila';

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

        return self::forTrip($invoice->trip);
    }

    /** @return array{start: string, end: string, billing_from: string, billing_to: string, payment_target: string}|null */
    public static function forTrip(Trip $trip): ?array
    {
        $date = $trip->deliveryLog?->delivered_at ?? $trip->scheduled_at;

        return $date === null ? null : self::forDate($date);
    }

    public static function tripDay(Trip $trip): ?string
    {
        $date = $trip->deliveryLog?->delivered_at ?? $trip->scheduled_at;

        return $date?->copy()->setTimezone(self::TIMEZONE)->toDateString();
    }

    /** @return array{start: string, end: string, billing_from: string, billing_to: string, payment_target: string} */
    public static function forDate(CarbonInterface $date): array
    {
        $day = CarbonImmutable::instance($date)->setTimezone(self::TIMEZONE)->startOfDay();
        $month = $day->startOfMonth();

        [$start, $end] = match (true) {
            $day->day <= 5 => [$month->subMonth()->day(26), $month->day(5)],
            $day->day <= 15 => [$month->day(6), $month->day(15)],
            $day->day <= 25 => [$month->day(16), $month->day(25)],
            default => [$month->day(26), $month->addMonth()->day(5)],
        };

        $billingTo = $end->addDays(3);
        $paymentDate = match ($end->day) {
            5 => $end->day(19),
            15 => $end->day(min(29, $end->daysInMonth)),
            25 => $end->startOfMonth()->addMonth()->day(9),
        };

        return [
            'start' => $start->toDateString(),
            'end' => $end->toDateString(),
            'billing_from' => $end->addDays(2)->toDateString(),
            'billing_to' => $billingTo->toDateString(),
            'payment_target' => $paymentDate->toDateString(),
        ];
    }
}
