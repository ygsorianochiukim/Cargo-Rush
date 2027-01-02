<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Finance\Models\Expense;
use App\Domain\Payroll\Models\PayRun;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Trip\Models\Trip;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DailyFundReport
{
    private const LABELS = [
        'billing_receipt' => 'Customer payment',
        'budget_approval' => 'Budget funding',
        'budget_disbursement' => 'Budget released',
        'budget_paid' => 'Budget payment',
        'cash_advance_payout' => 'Cash advance',
        'expense_payment' => 'Expense',
        'loan_payout' => 'Employee loan',
        'owner_payout' => 'Truck owner payment',
        'thirteenth_month_pay' => '13th Month Pay',
        'payroll_payment' => 'Payroll',
        'payroll_remittance' => 'Payroll remittance',
        'savings_refund' => 'Refund to Savings',
        'supplier_payment' => 'Supplier payment',
        'transfer' => 'Transfer',
        'trip_allowance' => 'Trip allowance',
        'trucker_payout' => 'Trucker payment',
        'balance_edit' => 'Manual balance adjustment',
    ];

    /** Compute balances from ledger postings, never from due dates or pending requests. */
    public function forDay(Company $company, string $day, ?CarbonImmutable $asOf = null): array
    {
        $start = CarbonImmutable::parse($day, BillingCutoff::TIMEZONE)->startOfDay()->utc();
        // Include postings through the current second for a same-day run.
        $through = ($asOf ?? CarbonImmutable::now())->utc()->startOfSecond();
        $end = $start->addDay()->min($through->addSecond());
        [$balances, $rows] = DB::transaction(function () use ($company, $start, $end): array {
            $account = DB::table('company_cash_flow_accounts')->where('company_id', $company->id)
                ->sharedLock()->first(CashFlowFunds::BALANCES);
            $ledger = DB::table('company_cash_flow_movements')->where('company_id', $company->id);
            // Back out postings beyond the reporting window from the current balances.
            $later = (clone $ledger)->where('created_at', '>=', $end)
                ->selectRaw(collect(CashFlowFunds::BALANCES)->map(fn ($field) => "SUM($field) AS $field")->implode(', '))->first();
            $balances = [];
            if ($account !== null) {
                foreach (CashFlowFunds::BALANCES as $field) {
                    $balances[$field] = (int) $account->{$field} - (int) $later->{$field};
                }
            }

            return [$balances, $ledger->where('created_at', '>=', $start)->where('created_at', '<', $end)
                ->orderBy('created_at')->orderBy('id')->get()];
        });

        $opening = $balances;
        foreach ($opening as $field => $value) {
            $opening[$field] = $value - $rows->sum($field);
        }

        return [
            'day' => $day, 'opening' => $opening, 'closing' => $balances,
            'entries' => $this->entries($company, $rows),
        ];
    }

    private function entries(Company $company, Collection $rows): array
    {
        $expenseIds = $rows->where('kind', 'expense_payment')->pluck('reference');
        $expenses = Expense::withTrashed()->where('company_id', $company->id)
            ->whereIn('cash_flow_payment_id', $expenseIds)
            ->with(['category:id,name', 'vehicle:id,plate', 'truck:id,plate', 'trip:id,destination'])
            ->get()->keyBy('cash_flow_payment_id');
        $tripIds = $rows->where('kind', 'trip_allowance')->map(fn ($row) => Str::beforeLast($row->reference, '-'));
        $trips = Trip::withTrashed()->where('company_id', $company->id)->whereKey($tripIds->values()->all())
            ->with(['vehicle:id,plate', 'truckerVehicle:id,plate'])->get()->keyBy('id');
        $runs = PayRun::query()->where('company_id', $company->id)
            ->whereIn('id', $rows->whereIn('kind', ['payroll_payment', 'payroll_remittance'])->pluck('reference'))
            ->get()->keyBy('id');

        $entries = [];
        foreach ($rows as $row) {
            $kind = Str::before($row->kind, '_reversal');
            $label = self::LABELS[$kind] ?? Str::headline($kind);
            $reference = $row->reference;
            $details = [];
            if ($kind === 'trip_allowance') {
                $reference = Str::beforeLast($reference, '-');
                $trip = $trips->get($reference);
                $details = [$trip?->vehicle?->plate ?? $trip?->truckerVehicle?->plate, $trip?->destination, $trip?->reference];
            } elseif ($kind === 'expense_payment' && ($expense = $expenses->get($reference))) {
                $label = $expense->category?->name ?? $label;
                $details = [$expense->vehicle?->plate ?? $expense->truck?->plate, $expense->trip?->destination,
                    $expense->payee, $expense->note, $expense->date?->format('M j')];
            } elseif (in_array($kind, ['payroll_payment', 'payroll_remittance'], true) && ($run = $runs->get($reference))) {
                $details = [$run->scope()->label(), $run->periodLabel()];
            }
            $details[] = $row->budget_subcategory;
            $entries[] = [
                'key' => $kind.':'.$reference,
                'kind' => $kind,
                'reversal' => $kind !== $row->kind || ($kind === 'trip_allowance' && $row->cash_on_hand_cents > 0),
                'time' => CarbonImmutable::parse($row->created_at, 'UTC')->tz(BillingCutoff::TIMEZONE)->format('g:i A'),
                'label' => implode(' · ', array_unique(array_filter([$label, ...$details]))),
                'changes' => array_map('intval', array_intersect_key((array) $row, array_flip(CashFlowFunds::BALANCES))),
            ];
        }

        return $entries;
    }
}
