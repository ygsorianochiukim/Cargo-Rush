<?php

declare(strict_types=1);

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Shared\Enums\StatusValue;
use Carbon\CarbonImmutable;

class BillingCutoffReminders
{
    /** @return list<array<string, mixed>> */
    public function forDay(string $day, bool $includePayments = true): array
    {
        $weeklyIds = BillingCutoff::weeklyCustomerIds();

        return [
            ...$this->events($day, $includePayments, $weeklyIds, weekly: false),
            ...($weeklyIds ? $this->events($day, $includePayments, $weeklyIds, weekly: true) : []),
        ];
    }

    private function events(string $day, bool $includePayments, array $weeklyIds, bool $weekly): array
    {
        $date = CarbonImmutable::parse($day, BillingCutoff::TIMEZONE);
        $events = [];

        // Payment targets can fall in the month after the cutoff closes.
        $earliest = $date->subMonthNoOverflow()->startOfDay();
        while ($date >= $earliest) {
            $cutoff = BillingCutoff::forDate($date, $weekly);
            $date = CarbonImmutable::parse($cutoff['start'], BillingCutoff::TIMEZONE)->subDay();
            $kind = match (true) {
                $day >= $cutoff['billing_from'] && $day <= $cutoff['billing_to'] => 'billing',
                $includePayments && $day === $cutoff['payment_target'] => 'payment',
                default => null,
            };
            if ($kind === null) {
                continue;
            }

            $summary = $this->cutoffBalance($cutoff, $kind === 'payment', $weeklyIds, $weekly);
            if ($summary['invoice_count'] > 0) {
                $events[] = ['id' => $kind.($weekly ? ':weekly:' : ':').$cutoff['start'], 'kind' => $kind, ...$cutoff, ...$summary];
            }
        }

        return $events;
    }

    /** @return array{invoice_count: int, balances: list<array{currency: string, balance_cents: int}>} */
    private function cutoffBalance(array $cutoff, bool $billed, array $weeklyIds, bool $weekly): array
    {
        $invoices = BillingCutoff::receivables($cutoff)
            ->when($weekly, fn ($query) => $query->whereIn('customer_id', $weeklyIds),
                fn ($query) => $query->where(fn ($customers) => $customers->whereNull('customer_id')->orWhereNotIn('customer_id', $weeklyIds)))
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
