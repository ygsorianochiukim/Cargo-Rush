<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Services;

use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\CrewCutoffDeduction;
use App\Domain\Payroll\Models\PayRun;
use App\Domain\Payroll\Models\PayRunLine;
use App\Domain\Payroll\Models\StoreCredit;
use App\Domain\Payroll\Support\PayPeriod;
use App\Domain\Shared\Enums\Role;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

class DriverPayService
{
    public function __construct(
        private readonly CrewPayReportService $crew,
        private readonly StoreCreditService $store,
    ) {}

    /** @return Collection<int, Employee> */
    public static function employeesFor(User $user): Collection
    {
        $role = $user->systemRole();
        if ($user->company_id === null || in_array($role, [Role::Customer, Role::Trucker, Role::TruckerDriver], true)) {
            return new Collection;
        }

        return Employee::query()->where('company_id', $user->company_id)
            ->where(function ($employees) use ($user, $role): void {
                $employees->where('user_id', $user->id);
                if ($role === Role::Driver) {
                    $employees->orWhere(fn ($legacy) => $legacy->whereNull('user_id')
                        ->whereHas('driver', fn ($driver) => $driver->where('user_id', $user->id)));
                }
            })->limit(2)->get();
    }

    /** @return array<string, mixed> */
    public function forMonth(Employee $employee, Carbon $month, bool $includeTrips): array
    {
        $start = $month->copy()->startOfMonth();
        $end = $month->copy()->endOfMonth();
        $dates = [$start->toDateString(), $end->toDateString()];
        $employeeId = $employee->getKey();

        $payslips = PayRunLine::query()
            ->where('employee_id', $employeeId)
            ->whereHas('payRun', fn ($run) => $run->whereIn('status', [PayRun::APPROVED, PayRun::PAID])
                ->whereBetween('period_end', $dates))
            ->with(['payRun', 'components'])
            ->get()
            ->sortByDesc(fn (PayRunLine $line) => $line->payRun->period_end)
            ->values()
            ->map(fn (PayRunLine $line): array => [
                'id' => $line->id,
                'reference' => $line->payRun->reference,
                'cutoff' => $line->payRun->periodLabel(),
                'status' => $line->payRun->status,
                'pay_date' => $line->payRun->pay_date?->toDateString(),
                'gross_cents' => $line->gross_cents,
                'deductions_cents' => $line->deductions_cents,
                'net_cents' => $line->net_cents,
                'deductions' => $this->crew->deductionsFor($line),
            ])->all();

        $cutoffs = $includeTrips ? $this->tripCutoffs($employee, $start, $end) : [];

        $loans = CrewCutoffDeduction::query()
            ->where('employee_id', $employeeId)
            ->whereIn('kind', ['loan', 'cash_advance'])
            ->whereBetween('period_end', $dates)
            ->orderByDesc('period_end')->latest('id')
            ->get()
            ->map(static fn (CrewCutoffDeduction $deduction): array => [
                'id' => $deduction->id,
                'kind' => $deduction->kind,
                'amount_cents' => $deduction->amount_cents,
                'note' => $deduction->note,
                'cutoff' => PayPeriod::formatRange(Carbon::parse($deduction->period_start), Carbon::parse($deduction->period_end)),
            ])->all();

        $charges = StoreCredit::query()->forEmployee($employeeId)
            ->whereBetween('charged_on', $dates)->inLedgerOrder()->get()
            ->map(static fn (StoreCredit $row): array => [
                'id' => $row->id,
                'kind_label' => $row->kind->label(),
                'signed_cents' => $row->signedCents(),
                'description' => $row->description,
                'outlet' => $row->outlet,
                'on' => $row->charged_on?->toDateString(),
                'from_payroll' => $row->isFromPayroll(),
            ])->all();

        return [
            'month' => $start->format('Y-m'),
            'payslips' => $payslips,
            'cutoffs' => $cutoffs,
            'loans' => $loans,
            'store' => [
                'balance_cents' => $this->store->balanceFor($employeeId, now()->toDateString()),
                'entries' => $charges,
            ],
        ];
    }

    private function tripCutoffs(Employee $employee, Carbon $start, Carbon $end): array
    {
        $report = $this->crew->forEmployee($employee, $start, $end);
        $first = $start->toDateString();
        $last = $end->toDateString();

        return collect($report['cutoffs'])
            ->filter(fn (array $cutoff): bool => $cutoff['end'] >= $first && $cutoff['end'] <= $last)
            ->map(fn (array $cutoff): array => [
                'label' => $cutoff['label'],
                'end' => $cutoff['end'],
                'trips' => array_map(static fn (array $trip): array => Arr::only($trip, [
                    'id', 'reference', 'on', 'origin', 'destination', 'plate',
                    'counted', 'pay_cents', 'paid_on_run', 'paid_on_run_status',
                    'start_odometer_km', 'end_odometer_km',
                ]), $cutoff['trips']),
            ])->values()->all();
    }
}
