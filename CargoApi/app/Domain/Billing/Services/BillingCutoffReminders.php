<?php

declare(strict_types=1);

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Shared\Enums\StatusValue;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

class BillingCutoffReminders
{
    /** @return list<array<string, mixed>> */
    public function forDay(string $day, bool $includePayments = true): array
    {
        $calendars = BillingCutoff::calendars();
        $events = [];
        foreach (array_keys($calendars) as $calendar) {
            array_push($events, ...$this->events($day, $includePayments, $calendars, $calendar));
        }

        return $events;
    }

    private function events(string $day, bool $includePayments, array $calendars, string $calendar): array
    {
        $date = CarbonImmutable::parse($day, BillingCutoff::TIMEZONE);
        $events = [];

        // Payment targets can fall in the month after the cutoff closes.
        $earliest = $date->subMonthNoOverflow()->startOfDay();
        while ($date >= $earliest) {
            $cutoff = BillingCutoff::forCalendar($date, $calendar);
            $date = CarbonImmutable::parse($cutoff['start'], BillingCutoff::TIMEZONE)->subDay();
            $kind = match (true) {
                $day >= $cutoff['billing_from'] && $day <= $cutoff['billing_to'] => 'billing',
                $includePayments && $day === $cutoff['payment_target'] => 'payment',
                default => null,
            };
            if ($kind === null) {
                continue;
            }

            $invoices = BillingCutoff::calendarInvoices($cutoff, $calendar, $calendars);
            if ($invoices === null) {
                continue;
            }
            $summary = $this->cutoffBalance($invoices, $kind === 'payment');
            if ($summary['invoice_count'] > 0) {
                $prefix = $calendar === 'regular' ? $kind : "{$kind}:{$calendar}";
                $event = ['id' => $prefix.':'.$cutoff['start'], 'kind' => $kind, ...$cutoff, ...$summary];
                // December 26 is also the start of the unsplit period for other customers.
                if ($calendar === 'cdo' && count($calendars['cdo']) === 1) {
                    $event['customer_id'] = $calendars['cdo'][0];
                }
                $events[] = $event;
            }
        }

        return $events;
    }

    /** @return array{invoice_count: int, balances: list<array{currency: string, balance_cents: int}>} */
    private function cutoffBalance(Builder $query, bool $billed): array
    {
        $invoices = $query
            ->select(['id', 'amount_cents', 'withholding_cents', 'currency'])
            ->withSum('allocations', 'amount_cents')
            ->whereIn('status', [StatusValue::Pending->value, StatusValue::Partial->value, StatusValue::Overdue->value])
            ->whereNull('billed_at', not: $billed)
            ->lazyById();

        $count = 0;
        $totals = [];
        foreach ($invoices as $invoice) {
            $balance = $invoice->balanceCents();
            if ($billed && $balance <= 0) {
                continue;
            }
            $count++;
            $totals[$invoice->currency] = ($totals[$invoice->currency] ?? 0) + $balance;
        }
        ksort($totals);

        $balances = [];
        foreach ($totals as $currency => $balance) {
            $balances[] = ['currency' => $currency, 'balance_cents' => $balance];
        }

        return ['invoice_count' => $count, 'balances' => $balances];
    }
}
