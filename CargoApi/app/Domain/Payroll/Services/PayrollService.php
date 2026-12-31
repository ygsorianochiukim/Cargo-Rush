<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Services;

use App\Domain\Accounting\DTO\JournalEntryData;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalService;
use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Finance\Models\LedgerEntry;
use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Notification\Services\NotificationService;
use App\Domain\Payroll\Models\CrewCutoffDeduction;
use App\Domain\Payroll\Models\MartLoanTransition;
use App\Domain\Payroll\Models\PayComponent;
use App\Domain\Payroll\Models\PayRun;
use App\Domain\Payroll\Models\PayRunLine;
use App\Domain\Payroll\Models\PayRunLineComponent;
use App\Domain\Payroll\Models\PayRunLineTrip;
use App\Domain\Payroll\Support\CrewLoanPlan;
use App\Domain\Payroll\Support\MonthlyShare;
use App\Domain\Payroll\Support\PayPeriod;
use App\Domain\Payroll\Support\PayrollCalendar;
use App\Domain\Payroll\Support\PayrollDeductionSettings;
use App\Domain\Shared\Enums\CrewEmployment;
use App\Domain\Shared\Enums\DeductionSchedule;
use App\Domain\Shared\Enums\JournalCategory;
use App\Domain\Shared\Enums\PayBasis;
use App\Domain\Shared\Enums\PayComponentKind;
use App\Domain\Shared\Enums\PayrollScope;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Enums\Tone;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PayrollService
{
    public function __construct(
        private readonly StatutoryDeductions $deductions,
        private readonly PayComponentService $components,
        private readonly TripPayService $tripPay,
        private readonly StoreCreditService $storeCredit,
        private readonly PayrollDebtRecovery $debtRecovery,
        private readonly JournalService $journal,
        private readonly NotificationService $notifications,
        private readonly Tenant $tenant,
        private readonly HiredOutCrew $hiredOut,
        private readonly CashFlowFunds $funds,
    ) {}

    /** @param array<string, mixed> $filters */
    public function paginate(array $filters = [], int $perPage = 25): LengthAwarePaginator
    {
        return PayRun::query()
            ->with(['lines.components', 'approvedBy:id,name', 'journalEntry:id,reference'])
            ->when(
                ! empty($filters['scope']),
                fn ($query) => $query->ofScope(PayrollScope::from((string) $filters['scope'])),
            )
            ->when(
                ! empty($filters['status']),
                fn ($query) => $query->whereIn('status', (array) $filters['status']),
            )
            ->when(
                ! empty($filters['from']),
                fn ($query) => $query->whereDate('period_start', '>=', $filters['from']),
            )
            ->when(
                ! empty($filters['to']),
                fn ($query) => $query->whereDate('period_end', '<=', $filters['to']),
            )
            ->inPayrollOrder()
            ->paginate($perPage);
    }

    public function find(string $id): PayRun
    {
        return PayRun::query()
            ->with([
                'lines.components.cutoffDeduction:id,kind',
                'lines.martLoanTransition',
                'lines.employee' => fn ($employees) => $employees->withTrashed()
                    ->select('id', 'employee_no', 'first_name', 'last_name', 'driver_id')
                    ->with(['driver' => fn ($drivers) => $drivers->withTrashed()->select('id', 'role')]),
                'lines.tripLinks.trip:id,reference,origin,destination,scheduled_at,driver_id,vehicle_id',
                'lines.tripLinks.trip.vehicle:id,plate',
                'lines.tripLinks.trip.deliveryLog:id,trip_id,delivered_at',
                'approvedBy:id,name',
                'journalEntry:id,reference',
            ])
            ->findOrFail($id);
    }

    public function build(
        Carbon $periodStart,
        Carbon $periodEnd,
        Carbon $payDate,
        ?User $author = null,
        ?PayRun $existing = null,
        PayrollScope $scope = PayrollScope::Office,
    ): PayRun {
        if ($existing !== null) {
            $this->mustBeOpen($existing);
            $scope = $existing->scope();
        }

        return DB::transaction(function () use ($periodStart, $periodEnd, $payDate, $author, $existing, $scope): PayRun {
            $settings = PayrollDeductionSettings::for($this->lockPayroll());
            $martConversion = $settings['mart_loan_term'] !== null || ($scope === PayrollScope::Crew && $settings['crew_loan_term']);

            if ($existing === null) {
                $this->mustNotOverlap($periodStart, $periodEnd, $scope);
            }

            $run = $existing === null ? new PayRun : PayRun::query()->lockForUpdate()->findOrFail($existing->getKey());
            if ($existing !== null) {
                $this->mustBeOpen($run);
            }

            $run->fill([
                'scope' => $scope->value,
                'period_start' => $periodStart->toDateString(),
                'period_end' => $periodEnd->toDateString(),
                'pay_date' => $payDate->toDateString(),
                'status' => PayRun::DRAFT,
                'links_trips' => true,
            ]);

            if ($author !== null && $run->created_by === null) {
                $run->created_by = $author->id;
            }

            $run->save();

            $byHand = $this->handAddedComponents($run);
            $requests = $run->lines()->where(fn ($q) => $q->whereNotNull('crew_loan')->orWhereNotNull('deduction_plan'))->get()->keyBy('employee_id');
            $issued = $requests->filter(fn (PayRunLine $line) => $line->issuedAtSetup());
            $editable = $run->lines()->whereNotIn('id', $issued->modelKeys());

            PayRunLineTrip::query()
                ->whereIn('pay_run_line_id', (clone $editable)->select('id'))
                ->delete();
            $editable->delete();

            $cutoff = $this->calendar()->classify($run->period_start, $run->period_end);
            $schedule = $this->schedule();

            $payable = $this->payable($run->period_end, $scope)->except($issued->keys()->all());
            $sheet = $scope === PayrollScope::Crew
                ? $this->tripPay->forEmployees($payable, $run->period_start, $run->period_end) : [];
            $spans = $scope === PayrollScope::Crew
                ? $this->hiredOut->spansFor($payable->pluck('driver_id')->all(), $run->period_start, $run->period_end)
                : [];

            $earnings = [];
            $monthlyBasics = [];
            $hiredWholeCutoff = [];

            foreach ($payable as $employee) {
                $hiredWhole = HiredOutCrew::coversWhole($spans[$employee->driver_id] ?? [], $run->period_start, $run->period_end);
                $earned = $this->earningsFor(
                    $employee,
                    $cutoff,
                    $sheet[$employee->getKey()] ?? null,
                    $run->period_end,
                    $hiredWhole,
                    $scope,
                );

                $earnings[$employee->getKey()] = $earned;
                $monthlyBasics[$employee->getKey()] = $earned['monthly_equivalent_cents'];
                $hiredWholeCutoff[$employee->getKey()] = $hiredWhole;
            }

            $components = $this->components->resolveFor(
                $payable->filter(fn (Employee $employee): bool => ! $hiredWholeCutoff[$employee->getKey()]
                    && $employee->primaryPayrollScope() === $scope
                    && ($monthlyBasics[$employee->getKey()] > 0
                        || ($scope === PayrollScope::Crew && $earnings[$employee->getKey()]['basis']->countsWork()))),
                $monthlyBasics,
                $run->period_start,
                $run->period_end,
                $cutoff,
            );

            $tabs = $this->storeCredit->available(
                $payable->modelKeys(),
                $run->period_end->toDateString(),
                $run->getKey(),
                reservations: ! $martConversion,
            );
            $dueDebt = $this->debtRecovery->due($run, $payable->modelKeys());

            foreach ($payable as $employee) {
                $this->writeLine(
                    $run,
                    $employee,
                    $cutoff,
                    $schedule,
                    $earnings[$employee->getKey()],
                    [
                        ...($components[$employee->getKey()] ?? []),
                        ...($byHand[$employee->getKey()] ?? []),
                    ],
                    $tabs[$employee->getKey()] ?? 0,
                    $dueDebt->get($employee->getKey(), collect()),
                    $martConversion,
                    previousLoan: $requests->get($employee->id)?->crew_loan,
                    deductionPlan: $requests->get($employee->id)?->deduction_plan,
                );
            }

            return $this->find($run->getKey());
        });
    }

    public function buildScheduledDraft(PayPeriod $period, Carbon $payDate, PayrollScope $scope): void
    {
        DB::transaction(function () use ($period, $payDate, $scope): void {
            $this->lockPayroll();
            $exists = PayRun::withTrashed()->ofScope($scope)
                ->whereDate('period_start', $period->start->toDateString())
                ->whereDate('period_end', $period->end->toDateString())
                ->exists();

            if ($exists || PayRun::query()->ofScope($scope)
                ->whereDate('period_start', '<=', $period->end->toDateString())
                ->whereDate('period_end', '>=', $period->start->toDateString())->exists()
                || $this->payable($period->end, $scope)->isEmpty()) {
                return;
            }

            $this->build($period->start, $period->end, $payDate, scope: $scope);
        });
    }

    /** Fill missing basic pay while the salary save holds the company payroll lock. */
    public function fillMissingSalary(Employee $employee, Carbon $effectiveFrom, PayrollScope $scope): void
    {
        $employeeId = $employee->getKey();
        $drafts = PayRun::query()->ofScope($scope)
            ->where('status', PayRun::DRAFT)
            ->whereDate('period_end', '>=', max($effectiveFrom->toDateString(), $employee->hired_on->toDateString()))
            ->orderBy('period_end')
            ->lockForUpdate()
            ->get();
        if ($drafts->isEmpty()) {
            return;
        }

        $calendar = $this->calendar();
        $schedule = $this->schedule();
        $settings = PayrollDeductionSettings::for($this->tenant->company());
        $martConversion = $settings['mart_loan_term'] !== null || ($scope === PayrollScope::Crew && $settings['crew_loan_term']);

        foreach ($drafts as $run) {
            $line = $run->lines()->with('components')->where('employee_id', $employeeId)->first();
            if ($line !== null && $line->basic_cents !== 0) {
                continue;
            }

            $cutoff = $calendar->classify($run->period_start, $run->period_end);
            $sheet = $scope === PayrollScope::Crew
                ? $this->tripPay->forEmployee($employee, $run->period_start, $run->period_end) : null;
            $spans = $scope === PayrollScope::Crew
                ? $this->hiredOut->spansFor([$employee->driver_id], $run->period_start, $run->period_end) : [];
            $hiredWhole = HiredOutCrew::coversWhole($spans[$employee->driver_id] ?? [], $run->period_start, $run->period_end);
            $earned = $this->earningsFor($employee, $cutoff, $sheet, $run->period_end, $hiredWhole, $scope);
            if ($earned['basic_cents'] <= 0 || ($scope === PayrollScope::Office && $earned['basis'] !== PayBasis::Monthly)) {
                continue;
            }

            $components = $this->components->resolveFor(
                ! $hiredWhole && $employee->primaryPayrollScope() === $scope ? [$employee] : [],
                [$employeeId => $earned['monthly_equivalent_cents']],
                $run->period_start,
                $run->period_end,
                $cutoff,
            );
            $balance = $this->storeCredit->available(
                [$employeeId], $run->period_end->toDateString(), $run->getKey(), reservations: ! $martConversion,
            );
            $debt = $this->debtRecovery->due($run, [$employeeId]);
            $line?->tripLinks()->delete();

            $this->writeLine(
                $run, $employee, $cutoff, $schedule, $earned, $components[$employeeId] ?? [],
                $balance[$employeeId] ?? 0, $debt->get($employeeId, collect()), $martConversion, $line,
            );
        }
    }

    /** @param array<string, mixed> $data */
    public function recordCrewDeduction(Employee $employee, PayPeriod $period, array $data): CrewCutoffDeduction
    {
        return DB::transaction(function () use ($employee, $period, $data) {
            $settings = PayrollDeductionSettings::for($this->lockPayroll());
            if (! $settings['crew_loan_term']) {
                return CrewCutoffDeduction::create($data);
            }
            abort_if($data['kind'] === 'loan' && $data['amount_cents'] > $settings['loan_max_amount_cents'],
                422, 'The principal exceeds the configured loan limit.');
            $run = PayRun::query()->ofScope(PayrollScope::Crew)
                ->whereDate('period_start', $period->start)->whereDate('period_end', $period->end)
                ->lockForUpdate()->first();
            abort_if($run && ! $run->isDraft(), 422, 'Choose an open payroll cutoff.');
            $deduction = CrewCutoffDeduction::create([...$data, 'apply_to_payroll' => true]);
            $this->applyCutoffDeduction($run, $employee->id);

            return $deduction;
        }, 3);
    }

    public function recordCashAdvance(Employee $employee, PayPeriod $period, array $data): CrewCutoffDeduction
    {
        return DB::transaction(function () use ($employee, $period, $data): CrewCutoffDeduction {
            $settings = PayrollDeductionSettings::for($this->lockPayroll());
            if ($data['amount_cents'] > $settings['cash_advance_max_amount_cents']) {
                throw ValidationException::withMessages(['amount_cents' => 'The advance exceeds the configured cash advance limit.']);
            }

            $scope = $employee->primaryPayrollScope();
            $apply = $scope === PayrollScope::Office || $settings['apply_crew_cash_advances'] || $settings['mart_loan_term'] !== null || $settings['crew_loan_term'] !== null;
            $end = $period->end->toDateString();
            $run = $apply ? PayRun::query()->ofScope($scope)
                ->whereDate('period_start', '<=', $end)
                ->whereDate('period_end', '>=', $end)
                ->lockForUpdate()->first() : null;
            abort_if($run !== null && ! $run->isDraft(), 422, 'Payroll for this cutoff is already approved. Choose an open cutoff.');

            $advance = CrewCutoffDeduction::create([
                ...$data,
                'employee_id' => $employee->getKey(),
                'payroll_scope' => $scope->value,
                'apply_to_payroll' => $apply,
            ]);

            $this->applyCutoffDeduction($run, $employee->getKey());

            return $advance;
        }, 3);
    }

    /** @param array<string, mixed> $data */
    public function scheduleCrewLoan(Employee $employee, PayPeriod $first, array $data, int $term, ?int $expectedRate = null): CrewCutoffDeduction
    {
        return DB::transaction(function () use ($employee, $first, $data, $term, $expectedRate): CrewCutoffDeduction {
            $settings = PayrollDeductionSettings::for($this->lockPayroll());
            if ($term > $settings['loan_max_cutoffs']) {
                throw ValidationException::withMessages(['loan_term' => 'The term exceeds the configured loan limit.']);
            }
            if ($data['amount_cents'] > $settings['loan_max_amount_cents']) {
                throw ValidationException::withMessages(['amount_cents' => 'The principal exceeds the configured loan limit.']);
            }
            $rate = PayrollDeductionSettings::rateForTerm($settings, $term);
            abort_if($expectedRate !== null && $expectedRate !== $rate, 409, 'The interest rate changed. Review the updated repayment preview before saving.');
            $periods = collect($this->calendar()->between($first->end, $first->end->copy()->addMonthsNoOverflow($term)))
                ->filter(fn (PayPeriod $period): bool => $period->end->gt($first->end))
                ->unique(fn (PayPeriod $period): string => $period->end->toDateString())
                ->prepend($first)->take($term)->values();

            return $this->writeLoanSchedule($employee->getKey(), PayrollScope::Crew, $periods, $data, $rate);
        }, 3);
    }

    /** @param SupportCollection<int, PayPeriod> $periods */
    private function writeLoanSchedule(string $employeeId, PayrollScope $scope, SupportCollection $periods, array $data, int $rate, ?MartLoanTransition $transition = null, ?array $payments = null): CrewCutoffDeduction
    {
        $runs = PayRun::query()->ofScope($scope)
            ->whereDate('period_end', '>=', $periods->first()->end->toDateString())
            ->whereDate('period_start', '<=', $periods->last()->end->toDateString())
            ->lockForUpdate()->get();

        $balance = (int) $data['amount_cents'];
        $term = $periods->count();
        $base = intdiv($balance, $term);
        $remainder = $balance % $term;
        $first = null;

        foreach ($periods as $index => $period) {
            $run = $runs->first(fn (PayRun $run): bool => $period->end->betweenIncluded($run->period_start, $run->period_end));
            abort_if($run !== null && ! $run->isDraft(), 422, 'A loan installment falls in a payroll cutoff that is already approved.');

            $principal = $base + (int) ($index < $remainder);
            $interest = intdiv($balance, 10_000) * $rate + intdiv(($balance % 10_000) * $rate + 5_000, 10_000);
            $balance -= $principal;

            $installment = CrewCutoffDeduction::create([
                ...$data,
                'employee_id' => $employeeId,
                'payroll_scope' => $scope->value,
                'period_start' => $period->start->toDateString(),
                'period_end' => $period->end->toDateString(),
                'amount_cents' => $payments[$index]['amount_cents'] ?? $principal + $interest,
                'loan_term' => $term,
                'installment_number' => $index + 1,
                'loan_rate_bp' => $rate,
                'loan_interest_cents' => $payments[$index]['interest_cents'] ?? $interest,
                'mart_loan_transition_id' => $transition?->id,
            ]);

            $this->applyCutoffDeduction($run, $employeeId);
            $first ??= $installment;
        }

        return $first;
    }

    private function applyCutoffDeduction(?PayRun $run, string $employeeId): void
    {
        $line = $run?->lines()->where('employee_id', $employeeId)->lockForUpdate()->first();
        if ($line !== null) {
            $line->setRelation('payRun', $run);
            $this->settleTotals($line);
        }
    }

    public function payable(Carbon|string|null $on = null, ?PayrollScope $scope = null)
    {
        $cutoffDate = Carbon::parse($on)->endOfDay();

        return Employee::query()
            ->where('status', StatusValue::Active->value)
            ->when($scope === PayrollScope::Office, fn ($query) => $query
                ->whereDate('hired_on', '<=', $cutoffDate->toDateString()))
            ->when($scope === PayrollScope::Crew, fn ($query) => $query
                ->whereNotNull('driver_id')
                ->whereHas('driver', fn ($driver) => $driver->where('employment', CrewEmployment::Company->value)))
            ->with(['jobPosition', 'contracts' => fn ($contracts) => $contracts->inForceOn($on)])
            ->orderBy('last_name')
            ->get()
            ->filter(function (Employee $employee) use ($on, $scope, $cutoffDate): bool {
                if ($scope === PayrollScope::Office) {
                    return $employee->isOfficePayrollStaff();
                }

                $contract = $employee->contractOn($on, $scope);

                if ($scope === PayrollScope::Crew) {
                    return $contract !== null || ! $employee->hired_on?->gt($cutoffDate);
                }

                if ($contract === null) {
                    return false;
                }

                $basis = $contract->pay_basis ?? PayBasis::Monthly;

                if (! $basis->countsWork()) {
                    return (int) $contract->amount_cents > 0;
                }

                return $employee->driver_id !== null;
            })
            ->values();
    }

    /** @param array{first: bool, only: bool, index: int, count: int} $cutoff */
    private function writeLine(
        PayRun $run,
        Employee $employee,
        array $cutoff,
        DeductionSchedule $schedule,
        array $earned,
        array $components,
        int $storeBalanceCents,
        SupportCollection $dueDebt,
        bool $martConversion,
        ?PayRunLine $existing = null,
        ?array $previousLoan = null,
        ?array $deductionPlan = null,
    ): PayRunLine {
        $monthly = $earned['monthly_equivalent_cents'];
        $manualComponents = $existing?->components->where('added_by_hand', true) ?? new EloquentCollection;

        $componentEarnings = 0;
        $componentDeductions = 0;
        $taxableEarnings = 0;
        $monthlyTaxableEarnings = 0;

        foreach ([...$components, ...$manualComponents->map(fn (PayRunLineComponent $component) => [
            'kind' => $component->kind->value,
            'amount_cents' => $component->amount_cents,
            'taxable' => $component->taxable,
        ])->all()] as $component) {
            if ($component['kind'] === PayComponentKind::Earning->value) {
                $componentEarnings += $component['amount_cents'];

                if ($component['taxable']) {
                    $taxableEarnings += $component['amount_cents'];
                    $monthlyTaxableEarnings += (int) ($component['monthly_cents'] ?? $component['amount_cents']);
                }

                continue;
            }

            $componentDeductions += $component['amount_cents'];
        }

        $basic = $earned['basic_cents'];

        $primaryPayroll = $run->scope() === $employee->primaryPayrollScope();
        $enrolled = $primaryPayroll && $this->benefitsEnabled()
            ? $employee->statutoryEnrolment()
            : ['sss' => false, 'philhealth' => false, 'pagibig' => false];

        $statutory = $this->deductions->for(
            $monthly,
            $basic + $taxableEarnings,
            $cutoff['index'],
            $cutoff['count'],
            $schedule,
            $enrolled,
            $monthlyTaxableEarnings,
        );
        $withholdingEnabled = $primaryPayroll && $employee->withholding_tax_enabled;
        $withholding = $withholdingEnabled ? $statutory['withholding_tax'] : 0;

        $employer = $this->deductions->employerFor(
            $monthly,
            $cutoff['index'],
            $cutoff['count'],
            $schedule,
            $enrolled,
        );

        // A zero-basic-pay draft line can already contain manually entered figures.
        $manualContributions = array_filter($existing?->only([
            'sss_cents', 'philhealth_cents', 'pagibig_cents', 'withholding_tax_cents',
            'employer_sss_cents', 'employer_ec_cents', 'employer_philhealth_cents', 'employer_pagibig_cents',
        ]) ?? []);
        if (! $employee->withholding_tax_enabled) {
            unset($manualContributions['withholding_tax_cents']);
        }

        $line = $existing ?? new PayRunLine([
            'allowance_cents' => 0,
            'overtime_cents' => 0,
            'adjustments_cents' => 0,
            'other_deductions_cents' => 0,
        ]);
        $line->fill([
            'pay_run_id' => $run->getKey(),
            'employee_id' => $employee->getKey(),
            'employee_no' => $employee->employee_no,
            'name' => trim($employee->first_name.' '.$employee->last_name),
            'position' => $employee->payrollPosition($run->scope())?->name ?? $employee->position,
            'pay_basis' => $earned['basis']->value,
            'crew' => $run->isCrewRun(),
            'basic_cents' => $basic,
            'days_worked' => $earned['days_worked'],
            'sheet_days' => $earned['sheet_days'],
            'trips' => $earned['trips'],
            'component_earnings_cents' => $componentEarnings,
            'component_deductions_cents' => $componentDeductions,
            'sss_cents' => $statutory['sss'],
            'philhealth_cents' => $statutory['philhealth'],
            'pagibig_cents' => $statutory['pagibig'],
            'withholding_tax_cents' => $withholding,
            'withholding_tax_enabled' => $withholdingEnabled,
            'calculated_withholding_tax_cents' => $statutory['withholding_tax'],
            'employer_sss_cents' => $employer['sss'],
            'employer_ec_cents' => $employer['ec'],
            'employer_philhealth_cents' => $employer['philhealth'],
            'employer_pagibig_cents' => $employer['pagibig'],
            'sss_enrolled' => $enrolled['sss'],
            'philhealth_enrolled' => $enrolled['philhealth'],
            'pagibig_enrolled' => $enrolled['pagibig'],
            'store_deduction_cents' => 0,
            ...$manualContributions,
        ]);

        $this->totalsOn($line)->save();

        $rows = array_map(
            static fn (array $component): array => [
                'pay_component_id' => $component['pay_component_id']
                    ?? ($component['component'] ?? null)?->getKey(),
                'name' => $component['name'],
                'kind' => $component['kind'],
                'taxable' => $component['taxable'],
                'amount_cents' => $component['amount_cents'],
                'added_by_hand' => $component['added_by_hand'] ?? false,
            ],
            $components,
        );
        if ($existing !== null) {
            $line->components()->where('added_by_hand', false)->delete();
        }
        $line->setRelation('components', $manualComponents->merge($line->components()->createMany($rows)));

        $line->deduction_plan = $existing?->deduction_plan ?? $deductionPlan;
        $sources = $this->debtRecovery->apply($line, $dueDebt);
        if (isset($previousLoan['request_status'])) {
            $line->crew_loan = $previousLoan;
        }
        $this->previewStoreDeduction($line, $storeBalanceCents, $martConversion, $sources);
        $this->totalsOn($line)->save();

        foreach ($earned['trip_shares'] as $tripId => $share) {
            PayRunLineTrip::create([
                'pay_run_line_id' => $line->getKey(),
                'trip_id' => $tripId,
                'employee_id' => $employee->getKey(),
                ...$share,
                'costed_cents' => $earned['basis'] === PayBasis::PerTrip ? $share['costed_cents'] : 0,
            ]);
        }

        return $line;
    }

    /**
     * @param  array{first: bool, only: bool, index: int, count: int}  $cutoff
     * @return array{basis: PayBasis, basic_cents: int, monthly_equivalent_cents: int, days_worked: int, sheet_days: int, trips: int, trip_shares: array<string, array{seat: string, salary_cents: ?int, costed_cents: int}>}
     */
    private function earningsFor(Employee $employee, array $cutoff, ?array $sheet = null, Carbon|string|null $on = null, bool $hiredWhole = false, ?PayrollScope $scope = null): array
    {
        $contract = $employee->contractOn($on, $scope);
        $basis = $contract?->pay_basis ?? PayBasis::Monthly;
        $rate = (int) ($contract?->amount_cents ?? 0);
        // A recorded crew share is payable even without a contract rate. Leave
        // unpriced trips unlinked so a later salary entry can still pay them.
        if ($scope === PayrollScope::Crew && $contract === null) {
            $recorded = array_filter($sheet['trip_shares'] ?? [], static fn (array $share): bool => $share['salary_cents'] > 0);
            if ($recorded !== []) {
                $basis = PayBasis::PerTrip;
                $sheet['trip_shares'] = $recorded;
                $sheet['trips'] = count($recorded);
            }
        }
        if ($hiredWhole && $basis !== PayBasis::PerTrip) {
            $rate = 0;
            $sheet = null;
        }
        $shares = $sheet['trip_shares'] ?? [];

        if ($basis === PayBasis::Monthly) {
            return [
                'basis' => $basis,
                'basic_cents' => MonthlyShare::forRun($rate, $cutoff['index'], $cutoff['count']),
                'monthly_equivalent_cents' => $rate,
                'days_worked' => 0,
                'sheet_days' => 0,
                'trips' => 0,
                'trip_shares' => $rate > 0 ? $shares : [],
            ];
        }

        $sheet ??= ['days' => 0, 'trips' => 0];

        $basic = $basis === PayBasis::Daily
            ? $sheet['days'] * $rate
            : array_sum(array_map(static fn (array $share): int => $share['salary_cents'] ?? $rate, $shares));

        $perMonth = max(1, $this->calendar()->runsPerMonth());

        return [
            'basis' => $basis,
            'basic_cents' => $basic,
            'monthly_equivalent_cents' => $basic * $perMonth,
            'days_worked' => $basis === PayBasis::Daily ? $sheet['days'] : 0,
            'sheet_days' => $sheet['days'],
            'trips' => $basis === PayBasis::PerTrip ? $sheet['trips'] : 0,
            'trip_shares' => $shares,
        ];
    }

    public function schedule(): DeductionSchedule
    {
        return $this->tenant->company()?->payroll_deduct_on ?? DeductionSchedule::Split;
    }

    public function benefitsEnabled(): bool
    {
        return $this->tenant->company()?->payroll_benefits_enabled ?? true;
    }

    public function calendar(): PayrollCalendar
    {
        return PayrollCalendar::for($this->tenant->company());
    }

    /** @param array<string, mixed> $changes */
    public function adjustLine(PayRunLine $line, array $changes): PayRunLine
    {
        return DB::transaction(function () use ($line, $changes): PayRunLine {
            $this->lockPayroll();
            $run = PayRun::query()->lockForUpdate()->findOrFail($line->pay_run_id);
            $this->mustBeOpen($run);
            $line = PayRunLine::query()->lockForUpdate()->findOrFail($line->getKey());
            $line->setRelation('payRun', $run);

            if (array_key_exists('deduction_plan', $changes)) {
                abort_if(! $line->employee_id || isset($line->crew_loan['request_status']), 422,
                    'This payslip cannot be changed while linked to a loan request.');
                $line->deduction_plan = $changes['deduction_plan'];
            }

            if (array_key_exists('withholding_tax_enabled', $changes)) {
                $enabled = (bool) $changes['withholding_tax_enabled'];
                $employee = $line->employee()->lockForUpdate()->first();
                abort_if($employee === null, 422, 'This employee is no longer available.');
                $employee->update(['withholding_tax_enabled' => $enabled]);
                if ($line->withholding_tax_enabled !== $enabled) {
                    $line->withholding_tax_cents = $enabled ? $line->calculated_withholding_tax_cents : 0;
                    $line->withholding_tax_enabled = $enabled;
                }
            }

            abort_if(! $line->withholding_tax_enabled && ($changes['withholding_tax_cents'] ?? 0) > 0, 422,
                'Enable withholding tax for this employee before entering a tax amount.');

            $line->fill(array_intersect_key($changes, array_flip([
                'allowance_cents', 'overtime_cents', 'adjustments_cents', 'adjustment_note',
                'sss_cents', 'philhealth_cents', 'pagibig_cents', 'withholding_tax_cents',
                'employer_sss_cents', 'employer_ec_cents', 'employer_philhealth_cents', 'employer_pagibig_cents',
                'other_deductions_cents', 'deduction_note',
            ])));

            return $this->settleTotals($line);
        }, 3);
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function handAddedComponents(PayRun $run): array
    {
        $kept = [];

        foreach ($run->lines()->with('components')->get() as $line) {
            foreach ($line->components as $component) {
                if (! $component->added_by_hand) {
                    continue;
                }

                $kept[$line->employee_id][] = [
                    'component' => null,
                    'pay_component_id' => $component->pay_component_id,
                    'name' => $component->name,
                    'kind' => $component->kind->value,
                    'taxable' => (bool) $component->taxable,
                    'amount_cents' => (int) $component->amount_cents,
                    'added_by_hand' => true,
                ];
            }
        }

        return $kept;
    }

    /** @param array{pay_component_id?: ?string, name?: ?string, amount_cents: int} $data */
    public function addDeduction(PayRunLine $line, array $data): PayRunLine
    {
        $this->mustBeOpen($line->payRun);

        $catalogue = isset($data['pay_component_id'])
            ? PayComponent::find($data['pay_component_id'])
            : null;

        abort_if(
            $catalogue !== null && $catalogue->kind !== PayComponentKind::Deduction,
            422,
            'That is an earning. Only deductions can be added to a payslip once the run is open — '
            .'an earning changes the tax base, so it goes on by working the run out again.',
        );

        $name = trim((string) ($data['name'] ?? $catalogue?->name ?? ''));

        abort_if($name === '', 422, 'Give the deduction a name, or pick one from the list.');

        return DB::transaction(function () use ($line, $catalogue, $name, $data): PayRunLine {
            $this->lockPayroll();
            $line = PayRunLine::query()->lockForUpdate()->findOrFail($line->id);
            $this->mustBeOpen($line->payRun);
            PayRunLineComponent::create([
                'pay_run_line_id' => $line->getKey(),
                'pay_component_id' => $catalogue?->getKey(),
                'name' => $name,
                'kind' => PayComponentKind::Deduction->value,
                'taxable' => false,
                'amount_cents' => max(0, (int) $data['amount_cents']),
                'added_by_hand' => true,
            ]);

            return $this->recountComponents($line->refresh());
        });
    }

    public function removeDeduction(PayRunLineComponent $component): PayRunLine
    {
        $line = $component->line;

        $this->mustBeOpen($line->payRun);

        abort_unless(
            $component->added_by_hand,
            422,
            'This one comes from the salary structure. End the assignment to stop it, or it will '
            .'be back the next time the run is worked out.',
        );

        return DB::transaction(function () use ($component, $line): PayRunLine {
            $this->lockPayroll();
            $line = PayRunLine::query()->lockForUpdate()->findOrFail($line->id);
            $this->mustBeOpen($line->payRun);
            $component->delete();

            return $this->recountComponents($line->refresh());
        });
    }

    private function recountComponents(PayRunLine $line): PayRunLine
    {
        $components = $line->components()->get();
        $line->setRelation('components', $components);

        $line->component_earnings_cents = (int) $components
            ->where('kind', PayComponentKind::Earning)
            ->sum('amount_cents');

        $line->component_deductions_cents = (int) $components
            ->where('kind', PayComponentKind::Deduction)
            ->sum('amount_cents');

        return $this->settleTotals($line);
    }

    public function requestCrewTerms(PayRun $run, string $lineId, ?int $term = null, ?int $expected = null, ?User $author = null): PayRun
    {
        return DB::transaction(function () use ($run, $lineId, $term, $expected, $author): PayRun {
            $settings = PayrollDeductionSettings::for($this->lockPayroll());
            $run = PayRun::query()->lockForUpdate()->findOrFail($run->id);
            $this->mustBeOpen($run);
            abort_unless($run->isCrewRun() && $settings['crew_loan_term'], 422, 'Enable crew loan conversion first.');
            $line = $run->lines()->lockForUpdate()->findOrFail($lineId);
            $plan = $line->crew_loan;
            abort_unless($plan && $line->employee_id, 422, 'No outstanding payroll loan.');
            $this->storeCredit->lockEmployees([$line->employee_id]);
            if ($term === null) {
                abort_if(isset($plan['request_status']), 409, 'Already sent to Loans.');
                $through = min(now()->toDateString(), $run->pay_date?->toDateString() ?? now()->toDateString());
                $plan['mart_through'] = max($run->period_end->toDateString(), $through);
                $plan['request_status'] = 'pending';
            } else {
                abort_unless(($plan['request_status'] ?? null) === 'pending' && $plan['principal_cents'] === $expected, 409, 'Reload the loan request.');
                abort_if($term < 1 || $term > min($settings['loan_max_cutoffs'], $expected), 422, 'Invalid repayment term.');
                $plan['term'] = $term;
                $plan['request_status'] = 'configured';
            }
            $line->crew_loan = $plan;
            $this->settleTotals($line);
            abort_unless($line->crew_loan && ($term === null || $line->crew_loan['request_status'] === 'configured'),
                409, 'Balance changed. Refresh Mart Utang before continuing.');
            if ($term !== null) {
                abort_if($expected > $settings['loan_max_amount_cents'], 422, 'The principal exceeds the configured loan limit.');
                // Reserve the payroll portion before refreshing any future draft installments.
                $line->crew_loan = [...$line->crew_loan, 'issued_at_setup' => true];
                $line->save();
                $this->storeCredit->settle(collect([$line]), $run->pay_date ?? now());
                $this->issueCrewLoans($run, $this->calendar(), $author, $line);
            }

            return $this->find($run->id);
        }, 3);
    }

    public function refreshStoreDeductions(PayRun $run): PayRun
    {
        return DB::transaction(function () use ($run): PayRun {
            $settings = PayrollDeductionSettings::for($this->lockPayroll());
            $martConversion = $settings['mart_loan_term'] !== null || ($run->isCrewRun() && $settings['crew_loan_term']);
            $run = PayRun::query()->lockForUpdate()->findOrFail($run->getKey());
            $this->mustBeOpen($run);

            $lines = $run->lines()->whereNotNull('employee_id')->with('components')->lockForUpdate()->get();
            $balances = $this->storeCredit->available(
                $lines->pluck('employee_id')->all(),
                $run->period_end->toDateString(),
                $run->getKey(),
                reservations: ! $martConversion,
            );
            $due = $this->debtRecovery->due($run, $lines->pluck('employee_id')->all());
            foreach ($lines as $line) {
                if ($line->issuedAtSetup()) {
                    continue;
                }
                $sources = $this->debtRecovery->apply($line, $due->get($line->employee_id, collect()));
                $this->previewStoreDeduction($line, $balances[$line->employee_id] ?? 0, $martConversion, $sources);
                $this->totalsOn($line)->save();
            }

            return $this->find($run->getKey());
        }, 3);
    }

    private function settleTotals(PayRunLine $line): PayRunLine
    {
        abort_if($line->issuedAtSetup(), 422, 'This payslip is linked to an issued loan. Choose another cutoff.');
        if ($line->employee_id !== null) {
            $due = $this->debtRecovery->due($line->payRun, [$line->employee_id]);
            $sources = $this->debtRecovery->apply($line, $due->get($line->employee_id, collect()));
        }
        $this->recapStore($line, $sources ?? []);
        $this->totalsOn($line);

        abort_if($line->net_cents < 0, 422, sprintf(
            'That would leave %s with a net pay of ₱%s. A payslip cannot pay less than nothing — '
            .'reduce the deduction, or carry the rest to the next run.',
            $line->name,
            number_format($line->net_cents / 100, 2),
        ));

        $line->save();

        return $line->refresh();
    }

    private function recapStore(PayRunLine $line, array $sources): void
    {
        $employee = $line->employee;
        $run = $line->payRun;
        $settings = PayrollDeductionSettings::for($this->tenant->company());
        $martConversion = $settings['mart_loan_term'] !== null || ($line->crew && $settings['crew_loan_term']);

        $wanted = $employee === null || $run === null
            ? (int) $line->store_deduction_cents
            : ($this->storeCredit->available(
                [$employee->getKey()],
                $run->period_end->toDateString(),
                $run->getKey(),
                reservations: ! $martConversion,
            )[$employee->getKey()] ?? 0);

        $this->previewStoreDeduction($line, $wanted, $martConversion, $sources);
    }

    private function previewStoreDeduction(PayRunLine $line, int $balance, bool $martConversion, array $sources): void
    {
        if ($line->deduction_plan !== null) {
            $mart = (int) $line->deduction_plan['mart_cents'];
            $scheduled = $line->scheduledDebtCents();
            abort_if($mart < 0 || $mart > $balance, 422, 'The Mart deduction exceeds the available balance.');
            abort_if($mart + $scheduled > $line->debtDeductionLimitCents($scheduled), 422,
                'Deductions exceed the 50% limit. Reduce the selected amounts.');
            // A manual split leaves the unpaid balance on its existing schedule.
            $line->crew_loan = null;
            $line->store_deduction_cents = $mart;

            return;
        }
        $term = $line->crew ? PayrollDeductionSettings::for($this->tenant->company())['crew_loan_term'] : null;
        if ($term !== null) {
            $this->planCrewLoan($line, $balance, $sources, $term);

            return;
        }
        $line->crew_loan = null;
        $line->store_deduction_cents = $this->storeDeductionFor($line, $balance, $martConversion);
    }

    private function planCrewLoan(PayRunLine $line, int $balance, array $sources, int $term): void
    {
        $previous = $line->crew_loan;
        if (isset($previous['request_status'])) {
            $term = $previous['term'];
            $balance = $this->storeCredit->balancesForApproval([$line->employee_id], $previous['mart_through'])[$line->employee_id];
        }
        $debt = $line->scheduledDebtCents();
        $room = max(0, $line->debtDeductionLimitCents($debt) - $debt);
        $line->store_deduction_cents = min($balance, $room);
        // No earnings this cutoff: leave debt outstanding without starting an interest-bearing loan.
        $line->crew_loan = $line->computedGrossCents() > 0
            ? CrewLoanPlan::make($sources, $balance - $line->store_deduction_cents, $term) : null;
        if ($line->crew_loan !== null) {
            if (isset($previous['request_status'])) {
                $same = $previous['sources'] == $sources && $previous['mart_cents'] === $line->crew_loan['mart_cents'];
                $line->crew_loan = [...$line->crew_loan, 'mart_through' => $previous['mart_through'],
                    'request_status' => $same ? $previous['request_status'] : 'pending'];
            }
            $line->debt_carried_forward_cents -= array_sum($sources);
        }
    }

    private function storeDeductionFor(PayRunLine $line, int $balance, bool $martConversion): int
    {
        if ($martConversion && $line->canConvertMartBalance()) {
            return $line->pendingMartTransferCents($balance) > 0 ? 0 : $balance;
        }

        $debt = $line->scheduledDebtCents();
        $remainingRoom = max(0, $line->debtDeductionLimitCents($debt) - $debt);

        return min($remainingRoom, $this->storeCredit->deductionFor($balance, $this->payBeforeStore($line)));
    }

    private function payBeforeStore(PayRunLine $line): int
    {
        return $line->computedGrossCents()
            - $line->computedDeductionsCents()
            + (int) $line->store_deduction_cents;
    }

    private function totalsOn(PayRunLine $line): PayRunLine
    {
        $line->gross_cents = $line->computedGrossCents();
        $line->deductions_cents = $line->computedDeductionsCents();
        $line->net_cents = $line->computedNetCents();

        return $line;
    }

    public function approve(PayRun $run, ?User $author = null): PayRun
    {
        return DB::transaction(fn (): PayRun => $this->approveLocked($run, $author), 3);
    }

    private function approveLocked(PayRun $run, ?User $author): PayRun
    {
        $company = $this->lockPayroll();
        $settings = PayrollDeductionSettings::for($company);

        $run = PayRun::query()->lockForUpdate()->findOrFail($run->getKey());

        $this->mustBeOpen($run);

        $run->load('lines.components', 'lines.tripLinks');

        abort_if(
            $run->lines->isEmpty(),
            422,
            $run->isCrewRun()
                ? 'This run has nobody on it. Check the company driver and helper roster for this cutoff, then build it again.'
                : 'This run has nobody on it. Check the active office roster for this cutoff, then build it again.',
        );

        $this->mustNotOverlap($run->period_start, $run->period_end, $run->scope(), $run);
        $this->mustNotRepayTrips($run);
        $employeeIds = $run->lines->pluck('employee_id')->filter()->values()->all();
        $this->storeCredit->lockEmployees($employeeIds);
        $due = $this->debtRecovery->due($run, $employeeIds);
        $term = $run->isCrewRun() ? $settings['crew_loan_term'] : null;
        $checkBalances = $term || $run->lines->contains(fn (PayRunLine $line) => $line->deduction_plan !== null);
        $balances = $checkBalances
            ? $this->storeCredit->balancesForApproval($employeeIds, $run->period_end->toDateString()) : [];
        foreach ($run->lines->whereNotNull('employee_id') as $line) {
            if ($line->issuedAtSetup()) {
                continue;
            }
            $preview = $line->crew_loan;
            abort_if(($preview['request_status'] ?? null) === 'pending', 422, 'Set repayment terms in Loans before approving payroll.');
            abort_if(isset($preview['request_status']) && $preview['term'] > $settings['loan_max_cutoffs'], 422, 'Loan term exceeds the company limit.');
            $previousNet = $line->net_cents;
            $reviewedInterest = $line->deduction_plan === null ? null : $line->components->sum('loan_interest_cents');
            $sources = $this->debtRecovery->apply($line, $due->get($line->employee_id, collect()));
            if ($line->deduction_plan !== null) {
                $this->previewStoreDeduction($line, $balances[$line->employee_id] ?? 0, false, $sources);
                abort_if($previousNet !== $line->computedNetCents() || $reviewedInterest !== $line->components->sum('loan_interest_cents'),
                    409, 'The payment or interest changed. Review deductions before approving payroll.');
            } elseif ($term) {
                $this->planCrewLoan($line, $balances[$line->employee_id] ?? 0, $sources, $term);
            }
            abort_if(($term && ($preview != $line->crew_loan || $previousNet !== $line->computedNetCents()))
                || (! $term && $preview !== null), 409, 'Deductions changed. Refresh Mart Utang and review the draft before approval.');
            abort_if(($line->crew_loan['principal_cents'] ?? 0) > $settings['loan_max_amount_cents'], 422,
                'The converted balance exceeds the company loan limit. Review deductions before approval.');
            $this->totalsOn($line)->save();
        }

        $run->forceFill([
            'status' => PayRun::APPROVED,
            'approved_at' => now(),
            'approved_by' => $author?->id,
        ])->save();

        if ($term) {
            // Settle the partial Mart payment before updating any future drafts.
            $this->storeCredit->settle($run->lines->reject->issuedAtSetup(), $run->pay_date ?? now());
            $this->issueCrewLoans($run, PayrollCalendar::for($company), $author);
        } elseif ($settings['mart_loan_term'] === null) {
            $this->capStoreAtApproval($run);
        } else {
            $this->applyMartConversions($run, $settings, PayrollCalendar::for($company), $author);
        }

        $negative = $run->lines->first(fn (PayRunLine $line): bool => (int) $line->net_cents < 0);

        abort_if($negative !== null, 422, sprintf(
            '%s’s payslip comes to ₱%s net. Correct the deductions on it before approving — a run '
            .'cannot pay anybody less than nothing, and it could not be put in the books.',
            $negative?->name,
            number_format(((int) $negative?->net_cents) / 100, 2),
        ));

        if (! $term) {
            $this->storeCredit->settle($run->lines->reject->issuedAtSetup(), $run->pay_date ?? now());
        }

        $this->notifications->pushToRoles(
            roles: [Role::Administrator, Role::Accountant],
            icon: 'badge',
            title: "Payroll {$run->reference} approved",
            detail: sprintf(
                '%s · %d staff · net ₱%s',
                $run->periodLabel(),
                $run->lines->count(),
                number_format($run->netCents() / 100, 2),
            ),
            tone: Tone::Info,
        );

        return $this->find($run->getKey());
    }

    public function markPaid(PayRun $run, ?User $author, string $fundingSource, string $subcategory): PayRun
    {
        return DB::transaction(function () use ($run, $author, $fundingSource, $subcategory): PayRun {
            $run = PayRun::query()->lockForUpdate()->findOrFail($run->getKey());

            abort_unless(
                $run->isApproved(),
                422,
                $run->isPaid()
                    ? "{$run->reference} has already been paid."
                    : 'Approve the run before paying it — approving is what freezes the figures.',
            );

            $run->load('lines.components');
            $run->loadMissing([
                'lines.employee' => fn ($employees) => $employees->withTrashed(),
                'lines.tripLinks' => fn ($links) => $links->where('costed_cents', '>', 0)
                    ->with(['trip.helpers' => fn ($helpers) => $helpers->withTrashed(), 'trip.deliveryLog']),
            ]);
            foreach ($run->lines as $line) {
                foreach ($line->tripLinks as $link) {
                    $link->update(['costed_cents' => $link->currentCostedCents($line->employee?->driver_id)]);
                }
            }

            $entry = $this->post($run, $author, $fundingSource);

            $run->forceFill([
                'status' => PayRun::PAID,
                'paid_at' => now(),
                'journal_entry_id' => $entry?->getKey(),
            ])->save();

            $this->funds->payFrom($run->company_id, 'payroll_payment', $run->id, $fundingSource, $run->netCents(), $author?->id, $subcategory);

            return $this->find($run->getKey());
        });
    }

    private function post(PayRun $run, ?User $author, string $fundingSource): ?JournalEntry
    {
        $codes = (array) config('cargo.payroll.accounts', []);
        $crewAccrual = (string) config('cargo.accounting.auto_post.accounts.crew_pay_accrued', '2110');
        $interestIncome = (string) config('cargo.accounting.auto_post.accounts.other_income', '4090');

        $accounts = Account::query()
            ->whereIn('code', [...array_values($codes), $crewAccrual, $interestIncome])
            ->get()
            ->keyBy('code');

        if (! $accounts->hasAny(array_values($codes))) {
            return null;
        }

        $statutory = $run->statutoryCents();
        $contributions = $statutory['sss'] + $statutory['philhealth'] + $statutory['pagibig'];
        $other = $statutory['other'];
        $loanInterest = (int) $run->lines->flatMap->components->sum('loan_interest_cents');

        $lines = [];

        $push = function (string $code, string $side, int $amount, string $memo) use (&$lines, $accounts): void {
            if ($amount <= 0) {
                return;
            }

            $account = $accounts->get($code);

            abort_if(
                $account === null,
                422,
                sprintf('Account %s is missing from the chart, so this run cannot be posted.', $code),
            );

            $lines[] = [
                'account_id' => $account->getKey(),
                'side' => $side,
                'amount_cents' => $amount,
                'memo' => $memo,
            ];
        };

        $salaries = $codes['salaries_expense'] ?? '5200';
        $crewWages = $codes['crew_wages_expense'] ?? '5020';

        if (! $accounts->has($crewWages)) {
            $crewWages = $salaries;
        }

        $crewGross = (int) $run->lines->where('crew', true)->sum('gross_cents');
        $alreadyAccrued = $accounts->has($crewAccrual)
            ? $this->accruedTripPay($run, $accounts->get($crewAccrual)->getKey())
            : 0;

        $push($crewWages, 'debit', $crewGross - $alreadyAccrued, 'Drivers’ and helpers’ wages');
        $push($crewAccrual, 'debit', $alreadyAccrued, 'Crew salaries accrued on delivered trips');
        $push($salaries, 'debit', $run->grossCents() - $crewGross, 'Office salaries and wages');

        $crewEmployerAccount = $codes['crew_employer_contributions_expense'] ?? $crewWages;
        $officeEmployerAccount = $codes['employer_contributions_expense'] ?? $salaries;

        if (! $accounts->has($crewEmployerAccount)) {
            $crewEmployerAccount = $crewWages;
        }

        if (! $accounts->has($officeEmployerAccount)) {
            $officeEmployerAccount = $salaries;
        }

        $employer = $run->employerContributionsCents()['total'];
        $crewEmployer = (int) $run->lines->where('crew', true)
            ->sum(static fn (PayRunLine $line): int => $line->employerContributionsCents());

        $push($crewEmployerAccount, 'debit', $crewEmployer, 'SSS, PhilHealth and Pag-IBIG — employer share, drivers and helpers');
        $push($officeEmployerAccount, 'debit', $employer - $crewEmployer, 'SSS, PhilHealth and Pag-IBIG — employer share, office');

        $push($codes['statutory_payable'] ?? '2200', 'credit', $contributions, 'SSS, PhilHealth and Pag-IBIG withheld');
        $push($codes['statutory_payable'] ?? '2200', 'credit', $employer, 'SSS, PhilHealth and Pag-IBIG — employer share');
        $push($codes['withholding_payable'] ?? '2160', 'credit', $statutory['withholding_tax'], 'Withholding tax on wages');
        $push($codes['accrued_wages'] ?? '2100', 'credit', $other - $loanInterest, 'Advances and other deductions recovered');
        $push($interestIncome, 'credit', $loanInterest, 'Employee loan interest');
        $paymentAccount = $fundingSource === 'cash_on_hand' ? ($codes['cash_on_hand'] ?? '1010') : ($codes['cash'] ?? '1020');
        $push($paymentAccount, 'credit', $run->netCents(), 'Net pay');

        $debits = array_sum(array_map(static fn (array $l): int => $l['side'] === 'debit' ? $l['amount_cents'] : 0, $lines));
        $credits = array_sum(array_map(static fn (array $l): int => $l['side'] === 'credit' ? $l['amount_cents'] : 0, $lines));

        abort_if($debits !== $credits, 422, sprintf(
            '%s does not add up — its payslips total ₱%s gross against ₱%s deducted and paid. '
            .'A payslip on it has been changed outside payroll; work the figures out again.',
            $run->reference,
            number_format($debits / 100, 2),
            number_format($credits / 100, 2),
        ));

        if ($lines === []) {
            return null;
        }

        return $this->journal->create(JournalEntryData::fromArray([
            'entry_date' => $run->pay_date?->toDateString() ?? now()->toDateString(),
            'category' => JournalCategory::Payroll->value,
            'memo' => sprintf('Payroll %s · %s', $run->reference, $run->periodLabel()),
            'status' => JournalEntry::POSTED,
            'source' => 'payroll',
            'source_type' => PayRun::class,
            'source_id' => $run->getKey(),
            'lines' => $lines,
        ]), $author);
    }

    private function accruedTripPay(PayRun $run, string $accountId): int
    {
        $logs = $run->lines->flatMap->tripLinks->map(fn (PayRunLineTrip $link) => $link->trip?->deliveryLog)
            ->filter(fn ($log) => $log?->posted_truck_id !== null && $log->posted_on !== null);

        if ($logs->isEmpty()) {
            return 0;
        }

        $postedSheetIds = JournalEntry::query()
            ->where('source', JournalEntry::AUTO)
            ->where('source_type', (new LedgerEntry)->getMorphClass())
            ->where('source_rule', 'sheet')
            ->where('status', JournalEntry::POSTED)
            ->whereHas('lines', fn ($lines) => $lines->where('account_id', $accountId)->where('credit_cents', '>', 0))
            ->select('source_id');

        $dates = $logs->map(fn ($log) => $log->posted_on->toDateString());
        $postedDays = LedgerEntry::query()
            ->whereIn('id', $postedSheetIds)
            ->whereIn('truck_id', $logs->pluck('posted_truck_id')->unique())
            ->whereDate('date', '>=', $dates->min())
            ->whereDate('date', '<=', $dates->max())
            ->get(['truck_id', 'date'])
            ->keyBy(fn (LedgerEntry $row) => $row->truck_id.'|'.$row->date->toDateString());

        return (int) $run->lines->where('crew', true)->sum(function (PayRunLine $line) use ($postedDays): int {
            $costed = $line->tripLinks->sum(function (PayRunLineTrip $link) use ($postedDays): int {
                $log = $link->trip?->deliveryLog;

                return $log?->posted_on !== null && $postedDays->has($log->posted_truck_id.'|'.$log->posted_on->toDateString())
                    ? $link->costed_cents : 0;
            });

            return min(max(0, $line->gross_cents), $costed);
        });
    }

    public function remit(PayRun $run, string $on, ?string $reference, ?User $author, string $fundingSource, string $subcategory): PayRun
    {
        return DB::transaction(function () use ($run, $on, $reference, $author, $fundingSource, $subcategory): PayRun {
            $run = PayRun::query()->lockForUpdate()->findOrFail($run->getKey());
            abort_unless($run->isPaid(), 422, "Mark {$run->reference} paid before recording what was sent to the agencies.");
            abort_if($run->isRemitted(), 422, sprintf(
                '%s was already recorded as remitted on %s.',
                $run->reference,
                $run->remitted_on?->format('M j, Y'),
            ));

            $run->load('lines.components');
            $number = PayRun::nextRemittanceNo((int) substr($on, 0, 4));
            $entry = $this->postRemittance($run, $on, $number, $reference, $author, $fundingSource);

            $run->forceFill([
                'remitted_on' => $on,
                'remittance_no' => $number,
                'remittance_reference' => $reference,
                'remittance_entry_id' => $entry?->getKey(),
            ])->save();

            $this->funds->payFrom($run->company_id, 'payroll_remittance', $run->id, $fundingSource, $run->owedToAgenciesCents(), $author?->id, $subcategory);

            return $this->find($run->getKey());
        });
    }

    private function postRemittance(PayRun $run, string $on, string $number, ?string $reference, ?User $author, string $fundingSource): ?JournalEntry
    {
        $codes = (array) config('cargo.payroll.accounts', []);
        $accounts = Account::query()->whereIn('code', array_values($codes))->get()->keyBy('code');

        if ($accounts->isEmpty()) {
            return null;
        }

        $statutory = $run->statutoryCents();
        $contributions = $statutory['sss'] + $statutory['philhealth'] + $statutory['pagibig']
            + $run->employerContributionsCents()['total'];
        $tax = $statutory['withholding_tax'];

        if ($contributions + $tax <= 0) {
            return null;
        }

        $lines = [];

        foreach ([
            [$codes['statutory_payable'] ?? '2200', 'debit', $contributions, 'SSS, PhilHealth and Pag-IBIG remitted'],
            [$codes['withholding_payable'] ?? '2160', 'debit', $tax, 'Withholding tax remitted to the BIR'],
            [$fundingSource === 'cash_on_hand' ? ($codes['cash_on_hand'] ?? '1010') : ($codes['cash'] ?? '1020'), 'credit', $contributions + $tax, 'Remittance'],
        ] as [$code, $side, $amount, $memo]) {
            if ($amount <= 0) {
                continue;
            }

            $account = $accounts->get($code);

            abort_if($account === null, 422, sprintf('Account %s is missing from the chart, so this remittance cannot be posted.', $code));

            $lines[] = ['account_id' => $account->getKey(), 'side' => $side, 'amount_cents' => $amount, 'memo' => $memo];
        }

        return $this->journal->create(JournalEntryData::fromArray([
            'entry_date' => $on,
            'category' => JournalCategory::Payroll->value,
            'memo' => sprintf(
                '%s · remittance for payroll %s · %s%s',
                $number,
                $run->reference,
                $run->periodLabel(),
                $reference ? " · agency ref {$reference}" : '',
            ),
            'status' => JournalEntry::POSTED,
            'source' => 'payroll',
            'source_type' => PayRun::class,
            'source_id' => $run->getKey(),
            'source_rule' => 'remittance',
            'lines' => $lines,
        ]), $author);
    }

    public function delete(PayRun $run): void
    {
        $this->mustBeOpen($run);

        DB::transaction(function () use ($run): void {
            $run = PayRun::query()->lockForUpdate()->findOrFail($run->id);
            $this->mustBeOpen($run);
            abort_if($run->lines()->whereHas('installments')->exists(), 422, 'This payroll has issued loans and cannot be deleted.');
            $run->lines()->delete();
            $run->delete();
        });
    }

    private function lockPayroll(): ?Company
    {
        $companyId = $this->tenant->id();

        return $companyId === null ? null : Company::query()->whereKey($companyId)->lockForUpdate()->first();
    }

    private function mustNotOverlap(Carbon $start, Carbon $end, PayrollScope $scope, ?PayRun $approving = null): void
    {
        $clash = PayRun::query()
            ->ofScope($scope)
            ->when($approving !== null, fn ($query) => $query
                ->whereKeyNot($approving->getKey())
                ->whereIn('status', [PayRun::APPROVED, PayRun::PAID]))
            ->whereDate('period_start', '<=', $end->toDateString())
            ->whereDate('period_end', '>=', $start->toDateString())
            ->orderBy('period_start')
            ->first();

        abort_if($clash !== null, 422, sprintf(
            '%s already covers %s. A period is paid on one run only — open that one%s.',
            $clash?->reference,
            $clash?->periodLabel(),
            $clash?->isDraft() ? ', or delete it first' : '',
        ));
    }

    private function mustNotRepayTrips(PayRun $run): void
    {
        $links = $run->lines->flatMap->tripLinks;

        if ($links->isEmpty()) {
            return;
        }

        $paid = PayRunLineTrip::query()
            ->settled()
            ->whereNotIn('pay_run_line_id', $run->lines->modelKeys())
            ->whereIn('trip_id', $links->pluck('trip_id')->unique()->all())
            ->get(['employee_id', 'trip_id'])
            ->filter(fn (PayRunLineTrip $settled): bool => $links->contains(
                fn (PayRunLineTrip $mine): bool => $mine->trip_id === $settled->trip_id
                    && $mine->employee_id === $settled->employee_id,
            ));

        abort_if($paid->isNotEmpty(), 422, sprintf(
            '%d trip(s) on %s have been paid on another run since it was worked out. '
            .'Work it out again before approving — that takes them off.',
            $paid->count(),
            $run->reference,
        ));
    }

    private function capStoreAtApproval(PayRun $run): void
    {
        $taking = $run->lines->reject->issuedAtSetup()->whereNull('deduction_plan')->filter(fn (PayRunLine $line): bool => (int) $line->store_deduction_cents > 0
            && $line->employee_id !== null);

        if ($taking->isEmpty()) {
            return;
        }

        $owed = $this->storeCredit->balancesForApproval(
            $taking->pluck('employee_id')->all(),
            $run->period_end->toDateString(),
        );

        foreach ($taking as $line) {
            $left = $this->storeDeductionFor($line, $owed[$line->employee_id] ?? 0, false);

            if ((int) $line->store_deduction_cents > $left) {
                $line->store_deduction_cents = $left;
                $this->totalsOn($line)->save();
            }
        }
    }

    private function issueCrewLoans(PayRun $run, PayrollCalendar $calendar, ?User $author, ?PayRunLine $selected = null): void
    {
        $end = $run->period_end;
        foreach ($selected ? [$selected] : $run->lines->reject->issuedAtSetup() as $line) {
            $plan = $line->crew_loan;
            if (! $plan) {
                continue;
            }
            $term = $plan['term'];
            $periods = collect($calendar->between($end, $end->copy()->addMonthsNoOverflow($term + 1)))
                ->filter(fn (PayPeriod $period): bool => $period->end->gt($end))
                ->unique(fn (PayPeriod $period) => $period->end->toDateString())->take($term)->values();
            abort_unless($periods->count() === $term, 422, 'Not enough future payroll cutoffs for this repayment schedule.');

            foreach ($plan['sources'] as $id => $amount) {
                $updated = CrewCutoffDeduction::query()->whereKey($id)->where('employee_id', $line->employee_id)
                    ->whereNull('converted_by_line_id')->update(['converted_cents' => $amount, 'converted_by_line_id' => $line->id]);
                abort_unless($updated === 1, 409, 'This deduction has already been converted. Refresh the draft.');
            }

            $transition = null;
            if ($plan['mart_cents'] > 0) {
                $debt = $line->scheduledDebtCents();
                $transition = MartLoanTransition::create([
                    'employee_id' => $line->employee_id, 'pay_run_line_id' => $line->id, 'recorded_by' => $author?->id,
                    'principal_cents' => $plan['mart_cents'], 'deduction_limit_cents' => $line->debtDeductionLimitCents($debt),
                    'scheduled_debt_cents' => $debt, 'loan_term' => $term, 'loan_rate_bp' => $plan['rate_bp'],
                ]);
                $this->storeCredit->transferToLoan($transition, $plan['mart_through'] ?? $end->toDateString());
            }
            $this->writeLoanSchedule($line->employee_id, PayrollScope::Crew, $periods, [
                'kind' => 'loan', 'amount_cents' => $plan['principal_cents'], 'recorded_by' => $author?->id,
                'source_line_id' => $line->id, 'note' => 'Unpaid crew deductions from '.$run->reference,
            ], $plan['rate_bp'], $transition, $plan['payments']);
        }
    }

    private function applyMartConversions(PayRun $run, array $settings, PayrollCalendar $calendar, ?User $author): void
    {
        $lines = $run->lines->reject->issuedAtSetup()->whereNotNull('employee_id')->whereNull('deduction_plan')->filter(fn (PayRunLine $line) => $line->canConvertMartBalance());
        $end = $run->period_end;
        $balances = $this->storeCredit->balancesForApproval($lines->pluck('employee_id')->all(), $end->toDateString());

        foreach ($lines as $line) {
            $debt = $line->scheduledDebtCents();
            $limit = $line->debtDeductionLimitCents($debt);

            $balance = $balances[$line->employee_id] ?? 0;
            $transfer = $balance > $limit - $debt;
            $line->store_deduction_cents = $transfer ? 0 : $balance;
            $this->totalsOn($line)->save();

            if ($transfer) {
                $defaultTerm = (int) $settings['mart_loan_term'];
                $term = min($defaultTerm, $balance);
                $rate = PayrollDeductionSettings::rateForTerm($settings, $defaultTerm);
                $periods = collect($calendar->between($end, $end->copy()->addMonthsNoOverflow($term + 1)))
                    ->filter(fn (PayPeriod $period): bool => $period->end->gt($end))
                    ->take($term)->values();

                $transition = MartLoanTransition::create([
                    'employee_id' => $line->employee_id,
                    'pay_run_line_id' => $line->id,
                    'recorded_by' => $author?->id,
                    'principal_cents' => $balance,
                    'deduction_limit_cents' => $limit,
                    'scheduled_debt_cents' => $debt,
                    'loan_term' => $term,
                    'loan_rate_bp' => $rate,
                ]);
                $this->storeCredit->transferToLoan($transition, $end->toDateString());
                $this->writeLoanSchedule($line->employee_id, $run->scope(), $periods, [
                    'kind' => 'loan', 'amount_cents' => $balance, 'recorded_by' => $author?->id,
                    'note' => 'Converted from Mart Utang on '.$run->reference,
                ], $rate, $transition);
            }
        }
    }

    private function mustBeOpen(PayRun $run): void
    {
        abort_if($run->isPaid(), 422, sprintf(
            '%s has been paid and is in the books. Correct it with a journal entry rather than by editing the run.',
            $run->reference,
        ));

        abort_if($run->isApproved(), 422, sprintf(
            '%s is approved, so its figures are frozen — payslips may already be out. '
            .'Build a new run, or post an adjustment.',
            $run->reference,
        ));
    }
}
