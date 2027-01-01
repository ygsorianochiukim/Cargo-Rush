<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Services;

use App\Domain\Hr\Models\Employee;
use App\Domain\Payroll\Models\MartLoanTransition;
use App\Domain\Payroll\Models\PayRun;
use App\Domain\Payroll\Models\PayRunLine;
use App\Domain\Payroll\Models\StoreCredit;
use App\Domain\Payroll\Support\PayrollDeductionSettings;
use App\Domain\Shared\Enums\StoreCreditKind;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;

class StoreCreditService
{
    /** Mart collections use today's posted balance even for a previous wage cutoff. */
    public function payrollDate(): string
    {
        return now('Asia/Manila')->toDateString();
    }

    public function balanceFor(string $employeeId, ?string $asOf = null): int
    {
        return $this->balances([$employeeId], $asOf)[$employeeId] ?? 0;
    }

    /**
     * @param  array<int, string>  $employeeIds
     * @return array<string, int>
     */
    public function balances(array $employeeIds, ?string $asOf = null): array
    {
        $balances = array_fill_keys($employeeIds, 0);

        if ($employeeIds === []) {
            return $balances;
        }

        $rows = StoreCredit::query()
            ->whereIn('employee_id', $employeeIds)
            ->when($asOf !== null, fn ($query) => $query->upTo($asOf))
            ->groupBy('employee_id', 'kind')
            ->selectRaw('employee_id, kind, SUM(amount_cents) as total')
            ->get();

        foreach ($rows as $row) {
            $kind = $row->kind instanceof StoreCreditKind
                ? $row->kind
                : StoreCreditKind::from((string) $row->kind);

            $balances[$row->employee_id] = ($balances[$row->employee_id] ?? 0)
                + $kind->sign() * (int) $row->total;
        }

        return array_map(static fn (int $balance): int => max(0, $balance), $balances);
    }

    /**
     * @param  array<int, string>  $employeeIds
     * @return array<string, int>
     */
    public function available(array $employeeIds, string $asOf, ?string $runId = null, bool $reservations = true): array
    {
        $available = array_fill_keys($employeeIds, 0);

        if ($employeeIds === []) {
            return $available;
        }

        $ownLines = $runId === null
            ? []
            : PayRunLine::query()->where('pay_run_id', $runId)->pluck('id')->all();

        $rows = StoreCredit::query()
            ->whereIn('employee_id', $employeeIds)
            ->where(fn ($query) => $query
                ->where('kind', '!=', StoreCreditKind::Charge->value)
                ->orWhereDate('charged_on', '<=', $asOf))
            ->when($ownLines !== [], fn ($query) => $query->where(fn ($inner) => $inner
                ->whereNull('pay_run_line_id')
                ->orWhereNotIn('pay_run_line_id', $ownLines)))
            ->groupBy('employee_id', 'kind')
            ->selectRaw('employee_id, kind, SUM(amount_cents) as total')
            ->get();

        foreach ($rows as $row) {
            $kind = $row->kind instanceof StoreCreditKind
                ? $row->kind
                : StoreCreditKind::from((string) $row->kind);

            $available[$row->employee_id] += $kind->sign() * (int) $row->total;
        }

        if ($reservations) {
            $reserved = PayRunLine::query()
                ->whereIn('employee_id', $employeeIds)
                ->where('store_deduction_cents', '>', 0)
                ->whereNull('crew_loan->issued_at_setup')
                ->whereHas('payRun', fn ($run) => $run
                    ->where('status', PayRun::DRAFT)
                    ->when($runId !== null, fn ($query) => $query->whereKeyNot($runId)))
                ->groupBy('employee_id')
                ->selectRaw('employee_id, SUM(store_deduction_cents) as total')
                ->pluck('total', 'employee_id');

            foreach ($reserved as $employeeId => $total) {
                $available[$employeeId] -= (int) $total;
            }
        }

        return array_map(static fn (int $cents): int => max(0, $cents), $available);
    }

    public function automaticDeduction(PayRunLine $line, int $balance): int
    {
        $debt = $line->scheduledDebtCents();
        $room = max(0, $line->debtDeductionLimitCents($debt) - $debt);

        return min($balance, $room);
    }

    /** Update automatic drafts while the employee's ledger is locked. Loan plans require separate review. */
    private function syncDrafts(string $employeeId): void
    {
        $settings = PayrollDeductionSettings::for(app(Tenant::class)->company());
        if ($settings['mart_loan_term'] !== null) {
            return;
        }

        $lines = PayRunLine::query()->where('employee_id', $employeeId)
            ->whereNull('deduction_plan')->whereNull('crew_loan')
            ->when($settings['crew_loan_term'], fn ($query) => $query->where('crew', false))
            ->whereHas('payRun', fn ($run) => $run->where('status', PayRun::DRAFT))
            ->with(['components', 'payRun:id,period_end,status'])
            ->orderBy('id')->lockForUpdate()->get()->sortBy('payRun.period_end');

        foreach ($lines as $line) {
            if (! $line->payRun?->isDraft()) {
                continue;
            }
            $available = $this->available([$employeeId], $this->payrollDate(), $line->pay_run_id);
            $amount = $this->automaticDeduction($line, $available[$employeeId]);
            if ($amount !== $line->store_deduction_cents) {
                $line->store_deduction_cents = $amount;
                $line->deductions_cents = $line->computedDeductionsCents();
                $line->net_cents = $line->computedNetCents();
                $line->save();
            }
        }
    }

    public function balancesForApproval(array $employeeIds, string $cutoff): array
    {
        $balances = array_fill_keys($employeeIds, 0);
        $entries = StoreCredit::query()->whereIn('employee_id', $employeeIds)
            ->where(fn ($query) => $query->where('kind', '!=', StoreCreditKind::Charge->value)
                ->orWhereDate('charged_on', '<=', $cutoff))
            ->orderBy('id')->lockForUpdate()->get(['employee_id', 'kind', 'amount_cents']);

        foreach ($entries as $entry) {
            $balances[$entry->employee_id] += $entry->signedCents();
        }

        return array_map(static fn (int $balance): int => max(0, $balance), $balances);
    }

    /** @param Collection<int, PayRunLine>|SupportCollection<int, PayRunLine> $lines */
    public function settle($lines, Carbon $paidOn): void
    {
        DB::transaction(function () use ($lines, $paidOn): void {
            // A delayed payroll can collect a charge newer than its scheduled pay date.
            $latest = StoreCredit::query()
                ->whereIn('employee_id', $lines->where('store_deduction_cents', '>', 0)->pluck('employee_id'))
                ->where('kind', StoreCreditKind::Charge->value)->upTo($this->payrollDate())
                ->selectRaw('employee_id, MAX(charged_on) as latest_charge')
                ->groupBy('employee_id')->pluck('latest_charge', 'employee_id');
            foreach ($lines as $line) {
                if ((int) $line->store_deduction_cents <= 0 || $line->employee_id === null) {
                    StoreCredit::query()->where('pay_run_line_id', $line->getKey())->delete();

                    continue;
                }

                StoreCredit::updateOrCreate(
                    ['pay_run_line_id' => $line->getKey()],
                    [
                        'employee_id' => $line->employee_id,
                        'kind' => StoreCreditKind::Payment->value,
                        'amount_cents' => (int) $line->store_deduction_cents,
                        'description' => 'Deducted on payslip',
                        'charged_on' => max($paidOn->toDateString(), $latest[$line->employee_id] ?? ''),
                    ],
                );
            }
        });
    }

    /** @param array<string, mixed> $attributes */
    public function record(Employee $employee, array $attributes, ?int $userId = null): StoreCredit
    {
        return DB::transaction(function () use ($employee, $attributes, $userId): StoreCredit {
            $this->lockEmployees([$employee->getKey()]);

            $entry = StoreCredit::create([
                'employee_id' => $employee->getKey(),
                'kind' => $attributes['kind'] ?? StoreCreditKind::Charge->value,
                'amount_cents' => (int) ($attributes['amount_cents'] ?? 0),
                'description' => $attributes['description'] ?? null,
                'outlet' => $attributes['outlet'] ?? null,
                'charged_on' => $attributes['charged_on'] ?? $this->payrollDate(),
                'notes' => $attributes['notes'] ?? null,
                'recorded_by' => $userId,
                'emart_checkout_key' => $attributes['emart_checkout_key'] ?? null,
                'emart_receipt' => $attributes['emart_receipt'] ?? null,
            ])->refresh();
            $this->syncDrafts($employee->getKey());

            return $entry;
        }, 3);
    }

    public function forget(StoreCredit $row): void
    {
        DB::transaction(function () use ($row): void {
            $this->lockEmployees([$row->employee_id]);
            abort_if($row->emart_checkout_key !== null, 422, 'This is an eMart receipt. Record any credit in the employee’s ledger.');
            abort_if($row->mart_loan_transition_id !== null, 422, 'A completed loan transfer cannot be removed from the ledger.');
            abort_if($row->isFromPayroll(), 422, 'This came off a payslip, so it cannot be removed here. Add a correcting charge instead.');
            $includedInTransfer = StoreCredit::query()->forEmployee($row->employee_id)
                ->where('kind', StoreCreditKind::LoanTransfer->value)
                ->where('created_at', '>=', $row->created_at)
                ->when($row->isCharge(), fn ($query) => $query->whereDate('charged_on', '>=', $row->charged_on))
                ->exists();
            abort_if($includedInTransfer, 422, 'This entry is part of a completed Mart transfer. Use a correcting entry to preserve the history.');
            $row->delete();
            $this->syncDrafts($row->employee_id);
        }, 3);
    }

    /** @param list<string> $employeeIds */
    public function lockEmployees(array $employeeIds): void
    {
        Employee::withTrashed()->whereKey($employeeIds)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    public function transferToLoan(MartLoanTransition $transition, string $cutoff): void
    {
        StoreCredit::create([
            'employee_id' => $transition->employee_id,
            'mart_loan_transition_id' => $transition->id,
            'kind' => StoreCreditKind::LoanTransfer,
            'amount_cents' => $transition->principal_cents,
            'description' => 'Mart Utang transferred to payroll loan',
            'recorded_by' => $transition->recorded_by,
            'charged_on' => $cutoff,
        ]);
    }

    /** @return Collection<int, StoreCredit> */
    public function ledgerFor(string $employeeId, int $limit = 100): Collection
    {
        return StoreCredit::query()
            ->forEmployee($employeeId)
            ->with('recordedBy:id,name')
            ->inLedgerOrder()
            ->limit($limit)
            ->get();
    }
}
