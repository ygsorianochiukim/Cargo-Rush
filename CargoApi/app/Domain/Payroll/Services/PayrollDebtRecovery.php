<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Services;

use App\Domain\Payroll\Models\CrewCutoffDeduction;
use App\Domain\Payroll\Models\PayRun;
use App\Domain\Payroll\Models\PayRunLine;
use App\Domain\Payroll\Models\PayRunLineComponent;
use App\Domain\Shared\Enums\PayComponentKind;
use App\Domain\Shared\Enums\PayrollScope;
use Illuminate\Support\Collection;

class PayrollDebtRecovery
{
    /** @param list<string> $employeeIds */
    public function due(PayRun $run, array $employeeIds): Collection
    {
        $settled = fn ($query) => $query->committed();
        $deductions = CrewCutoffDeduction::query()->whereIn('employee_id', $employeeIds)
            ->when(! $run->isCrewRun(), fn ($query) => $query->whereNull('source_line_id'))
            ->whereDate('period_end', '<=', $run->period_end->toDateString())
            ->where(fn ($query) => $query->where(fn ($loan) => $loan->where('kind', 'loan')->whereNotNull('loan_term'))
                ->orWhere(fn ($entry) => $entry->whereIn('kind', ['loan', 'other'])->where('apply_to_payroll', true))
                ->orWhere(fn ($advance) => $advance->where('kind', 'cash_advance')->where(fn ($eligible) => $eligible
                    ->where('payroll_scope', PayrollScope::Office->value)->orWhere('apply_to_payroll', true))))
            ->withSum(['payrollComponents as collected_cents' => $settled], 'amount_cents')
            ->withSum(['payrollComponents as collected_interest_cents' => $settled], 'loan_interest_cents')
            ->orderBy('period_end')->orderBy('id')->get();

        if ($deductions->isEmpty()) {
            return collect();
        }

        $legacySettled = $this->legacySettled($deductions, $run);
        // Converted principal is owed on its replacement schedule only.
        foreach ($deductions as $row) {
            $row->collected_cents = (int) $row->collected_cents + $row->converted_cents;
        }

        return $deductions->reject(fn (CrewCutoffDeduction $row): bool => isset($legacySettled[$row->id])
            || $row->amount_cents <= (int) $row->collected_cents)->groupBy('employee_id');
    }

    public function options(PayRunLine $line, Collection $due, int $mart): ?array
    {
        if ($line->issuedAtSetup() || isset($line->crew_loan['request_status'])
            || ($mart === 0 && $due->isEmpty() && $line->deduction_plan === null && ! $line->store_deduction_cents && ! $line->scheduledDebtCents())) {
            return null;
        }

        $selected = $line->components->pluck('amount_cents', 'crew_cutoff_deduction_id');

        return [
            'manual' => $line->deduction_plan !== null,
            'limit_cents' => $line->debtDeductionLimitCents($line->scheduledDebtCents()),
            'mart_cents' => $mart,
            'items' => $due->map(static fn (CrewCutoffDeduction $row): array => [
                'id' => $row->id,
                'label' => $row->payrollLabel(),
                'kind' => $row->kind,
                'due' => $row->period_end,
                'balance_cents' => $row->amount_cents - (int) $row->collected_cents,
                'interest_cents' => max(0, (int) $row->loan_interest_cents - (int) $row->collected_interest_cents),
                'selected_cents' => (int) $selected->get($row->id, 0),
            ])->values(),
        ];
    }

    /** @return array<string, int> Unpaid original principal eligible for conversion. */
    public function apply(PayRunLine $line, Collection $due): array
    {
        $existing = $line->components->filter(fn (PayRunLineComponent $row): bool => $row->isScheduledDebt());
        $line->component_deductions_cents -= (int) $existing->sum('amount_cents');
        $room = $line->debtDeductionLimitCents(0);
        $plan = $line->deduction_plan;
        $payments = collect($plan['payments'] ?? [])->pluck('amount_cents', 'id');
        abort_if($payments->keys()->diff($due->pluck('id'))->isNotEmpty(), 422,
            'A selected deduction is no longer due for this employee. Review the balances again.');
        $pending = 0;
        $components = [];
        $sources = [];

        foreach ($due as $row) {
            $outstanding = $row->amount_cents - (int) $row->collected_cents;
            $payment = $plan === null ? min($outstanding, $room) : (int) $payments->get($row->id, 0);
            abort_if($payment < 0 || $payment > $outstanding, 422, 'A deduction exceeds the outstanding balance.');
            abort_if($payment > $room, 422, 'Deductions exceed the 50% limit. Reduce the selected amounts.');
            $room -= $payment;
            $pending += $outstanding - $payment;
            $interest = max(0, (int) $row->loan_interest_cents - (int) $row->collected_interest_cents);
            // Interest is collected first. Never refinance interest or a converted installment.
            $principal = $outstanding - max($payment, $interest);
            if ($principal > 0 && ! $row->source_line_id && ! $row->mart_loan_transition_id && ! $row->converted_by_line_id
                && $row->payroll_scope === PayrollScope::Crew->value) {
                $sources[$row->id] = $principal;
            }
            if ($payment === 0) {
                continue;
            }

            $components[] = [
                'name' => $row->payrollLabel(),
                'kind' => PayComponentKind::Deduction->value,
                'taxable' => false,
                'amount_cents' => $payment,
                'loan_interest_cents' => min($payment, $interest),
                'crew_cutoff_deduction_id' => $row->id,
            ];
        }

        if ($existing->isNotEmpty()) {
            $line->components()->whereKey($existing->modelKeys())->delete();
        }
        $allocated = $line->components()->createMany($components);
        $line->component_deductions_cents += (int) $allocated->sum('amount_cents');
        $line->debt_carried_forward_cents = $pending;
        $line->setRelation('components', $line->components->diff($existing)->merge($allocated));

        return $sources;
    }

    private function legacySettled(Collection $deductions, PayRun $run): array
    {
        // Earlier payslips had generated deductions but no link to their original entry.
        $unlinked = $deductions->filter(fn (CrewCutoffDeduction $row): bool => (int) $row->collected_cents === 0);
        if ($unlinked->isEmpty()) {
            return [];
        }

        $legacy = PayRunLineComponent::query()->whereNull('crew_cutoff_deduction_id')
            ->whereNull('pay_component_id')->where('added_by_hand', false)->where('kind', PayComponentKind::Deduction->value)
            ->where(fn ($query) => $query->where('name', 'Cash advance')->orWhere('name', 'like', 'Loan installment %')
                ->orWhere('name', 'like', 'Mart loan installment %'))
            ->whereHas('line', fn ($line) => $line->whereIn('employee_id', $unlinked->pluck('employee_id')->unique()->all())
                ->whereHas('payRun', fn ($payroll) => $payroll->whereIn('status', [PayRun::APPROVED, PayRun::PAID])
                    ->whereDate('period_start', '<=', $run->period_end->toDateString())
                    ->whereDate('period_end', '>=', $unlinked->min('period_end'))))
            ->with('line.payRun')->orderBy('id')->get();

        $settled = [];
        $byEmployee = $unlinked->groupBy('employee_id');
        foreach ($legacy as $component) {
            $source = $component->line->payRun;
            $match = $byEmployee->get($component->line->employee_id)?->first(fn (CrewCutoffDeduction $row): bool => ! isset($settled[$row->id]) && $row->amount_cents === $component->amount_cents
                && $row->payrollLabel() === $component->name && $row->payroll_scope === $source->scope()->value
                && $row->period_end >= $source->period_start->toDateString() && $row->period_end <= $source->period_end->toDateString());
            if ($match !== null) {
                $settled[$match->id] = true;
            }
        }

        return $settled;
    }
}
