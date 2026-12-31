<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Billing\Services\BillingCutoffReminders;
use App\Domain\Finance\Models\Expense;
use App\Domain\Finance\Models\ScheduledExpense;
use App\Domain\Payroll\Models\PayRun;
use App\Domain\Shared\Enums\PayrollScope;
use App\Domain\Tenancy\Models\Company;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

final class FinanceCalendar
{
    public function __construct(
        private readonly FinanceQueue $queue,
        private readonly OwnerPayablesService $owners,
        private readonly BillingCutoffReminders $billing,
    ) {}

    /** @return list<string> */
    public function lines(Company $company, string $today): array
    {
        $day = Carbon::parse($today)->startOfDay();
        $end = $day->copy()->addDays(7);
        $through = $end->toDateString();
        $events = [];
        $totals = [];
        $openCutoffs = [];
        foreach ($this->queue->outstanding(forDiscord: true) as $item) {
            $date = $item['due_on'];
            if ($item['tab'] === 'subcontracted') {
                $openCutoffs[$item['period_start']][] = $item;

                continue;
            }
            if ($date === null || $date > $through) {
                continue;
            }
            $label = match ($item['tab']) {
                'rented' => isset($item['period_label'])
                    ? 'Owner payments · '.$item['period_label']
                    : 'Truck rent',
                'scheduled' => 'Scheduled bill · '.$this->safeLabel($item['detail'] ?: $item['name']),
                'cards' => 'Credit cards',
                'payroll' => ($item['settle_at'] === PayrollScope::Crew->route() ? 'Crew' : 'Office')
                    .(str_ends_with($item['id'], ':statutory') ? ' payroll remittance' : ' payroll · approved'),
                default => $item['settle_at'] === '/billing' ? 'Supplier bills' : 'Expenses',
            };
            [$count, $amount] = $totals[$date][$label][$item['currency']] ?? [0, 0];
            $totals[$date][$label][$item['currency']] = [$count + 1, $amount + $item['amount_cents']];
        }
        foreach ($totals as $date => $labels) {
            foreach ($labels as $label => $currencies) {
                foreach ($currencies as $currency => [$count, $amount]) {
                    $events[$date][] = $label.($count > 1 ? " × {$count}" : '').' · '.$this->money($currency, $amount);
                }
            }
        }

        // Show recurring bills before the scheduler creates the actual payable three days out.
        $rules = ScheduledExpense::query()->where('active', true)->whereDate('next_due_on', '<=', $through)->get();
        $raised = Expense::withTrashed()->whereIn('scheduled_expense_id', $rules->modelKeys())
            ->get(['scheduled_expense_id', 'scheduled_due_on'])
            ->mapWithKeys(fn (Expense $e) => [$e->scheduled_expense_id.':'.$e->scheduled_due_on?->toDateString() => true]);
        foreach ($rules as $rule) {
            $date = $rule->next_due_on->toDateString();
            if (! isset($raised[$rule->id.':'.$date])) {
                $events[$date][] = 'Scheduled bill · '.$this->safeLabel($rule->name).' · '.$this->money('PHP', $rule->amount_cents).' · awaiting posting';
            }
        }

        $owners = $this->owners->calendar();
        foreach ($owners->between($day, $end) as $period) {
            $date = $period->end->toDateString();
            if ($date <= $through && $period->start->toDateString() >= OwnerPayablesService::FIRST_PORTAL_CUTOFF) {
                $events[$date][] = 'Owner cutoff · '.$period->label().' · billing '.$owners->releaseFor($period->end)->format('j M Y');
            }
        }
        $this->payroll($events, $company, $day, $end);

        foreach ($this->billing->forDay($today) as $reminder) {
            if ($reminder['start'] < OwnerPayablesService::FIRST_PORTAL_CUTOFF) {
                continue;
            }
            $action = $reminder['kind'] === 'billing' ? 'Bill by '.$reminder['billing_to'] : 'Follow up on payment';
            $events[$today][] = $action.' · trips '.$reminder['start'].' to '.$reminder['end'].' · invoices '.$reminder['invoice_count'];
        }

        ksort($events);
        $lines = [];
        // Owner billing follows the cutoff by 25 days, well beyond the normal seven-day preview.
        ksort($openCutoffs);
        foreach ($openCutoffs as $items) {
            $first = $items[0];
            $date = $first['due_on'];
            $billing = match (true) {
                $date === $today => 'billing today',
                $date < $today => 'overdue since '.Carbon::parse($date)->format('j M Y'),
                default => 'billing '.Carbon::parse($date)->format('j M Y'),
            };
            $lines[] = ($lines === [] ? "**Open subcontracted cutoffs**\n" : '').'• '.$first['period_label'].' · '.$billing
                .' · '.count($items).(count($items) === 1 ? ' owner' : ' owners').' · '.$this->money('PHP', array_sum(array_column($items, 'amount_cents')));
        }
        foreach ($events as $date => $entries) {
            sort($entries);
            $prefix = $date === $today ? 'Today' : ($date < $today ? 'Overdue' : 'Upcoming');
            $heading = "**{$prefix} · ".Carbon::parse($date)->format('j M Y').'**';
            foreach ($entries as $index => $text) {
                $lines[] = ($index === 0 ? $heading."\n" : '').'• '.$text;
            }
        }

        return $lines;
    }

    private function payroll(array &$events, Company $company, Carbon $day, Carbon $end): void
    {
        $calendar = $company->payrollCalendar();
        $earliest = $day->copy()->subDays(32);
        $runs = PayRun::query()->whereDate('period_start', '>=', OwnerPayablesService::FIRST_PORTAL_CUTOFF)
            ->where(fn ($query) => $query->whereDate('period_end', '>=', $earliest)
                ->orWhere('status', PayRun::DRAFT))
            ->get(['period_start', 'period_end', 'scope', 'pay_date', 'status']);
        $byPeriod = [];
        foreach ($runs as $run) {
            $date = $run->pay_date?->toDateString();
            $byPeriod[$run->period_end?->toDateString()][$run->scope()->value] = $run;
            if ($run->isDraft() && $date && $date <= $end->toDateString()) {
                $events[$date][] = $run->scope()->label().' · draft needs review · '.$run->periodLabel();
            }
        }
        foreach ($calendar->between($earliest, $end) as $period) {
            if ($period->start->toDateString() < OwnerPayablesService::FIRST_PORTAL_CUTOFF) {
                continue;
            }
            $cutoff = $period->end->toDateString();
            $dates = [];
            foreach (PayrollScope::cases() as $scope) {
                $run = $byPeriod[$cutoff][$scope->value] ?? null;
                if ($run?->isPaid()) {
                    continue;
                }
                $pay = $run?->pay_date ?? $calendar->fixedPayDate($period, $scope) ?? $calendar->releaseFor($period->end);
                $dates[] = ucfirst($scope->value).' pay '.$pay->format('j M');
                if (! $run && $pay->betweenIncluded($day, $end)) {
                    $events[$pay->toDateString()][] = $scope->label().' · planned pay date · no run yet · '.$period->label();
                }
            }
            if ($dates && $period->end->betweenIncluded($day, $end)) {
                $events[$cutoff][] = 'Payroll cutoff · '.$period->label().' · '.implode(' · ', $dates);
            }
        }
    }

    private function safeLabel(string $name): string
    {
        return Str::limit(Str::squish(preg_replace('/[^\pL\pN .,&()\/-]/u', ' ', $name)), 80);
    }

    private function money(string $currency, int $amount): string
    {
        return $currency.' '.number_format($amount / 100, 2);
    }
}
