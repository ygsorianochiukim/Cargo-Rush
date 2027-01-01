<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Services;

use App\Domain\Finance\Models\LedgerEntry;
use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\Position;
use App\Domain\Payroll\Models\PayRun;
use App\Domain\Payroll\Models\PayRunLine;
use App\Domain\Payroll\Models\PayRunLineTrip;
use App\Domain\Payroll\Support\MonthlyShare;
use App\Domain\Payroll\Support\PayPeriod;
use App\Domain\Payroll\Support\PayrollCalendar;
use App\Domain\Payroll\Support\PayrollDeductionSettings;
use App\Domain\Shared\Enums\CrewEmployment;
use App\Domain\Shared\Enums\CrewRole;
use App\Domain\Shared\Enums\PayBasis;
use App\Domain\Shared\Enums\PayComponentKind;
use App\Domain\Shared\Enums\PayrollScope;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trip\Models\Trip;
use App\Domain\Vehicle\Models\VehicleDriverAssignment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class CrewPayReportService
{
    public function __construct(
        private readonly HiredOutCrew $hiredOut,
        private readonly TripPayService $tripPay,
        private readonly Tenant $tenant,
        private readonly StoreCreditService $storeCredit,
        private readonly PayrollDebtRecovery $debtRecovery,
    ) {}

    /** @return list<array<string, mixed>> */
    public function roster(): array
    {
        $calendar = PayrollCalendar::for($this->tenant->company());
        $closed = $calendar->justClosed();

        $people = Employee::query()
            ->whereNotNull('driver_id')
            ->whereHas('driver', fn ($driver) => $driver->where('employment', CrewEmployment::Company->value))
            ->with(['driver:id,name,role,status,licence_no', 'contracts' => fn ($contracts) => $contracts->inForceOn($closed->end)])
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get();

        $sheet = $this->tripPay->forEmployees($people, $closed->start, $closed->end);

        $holding = VehicleDriverAssignment::query()
            ->open()
            ->onHiredTrucks()
            ->whereIn('driver_id', $people->pluck('driver_id')->all())
            ->with(['vehicle' => static fn ($vehicle) => $vehicle->withTrashed()->select(['id', 'plate', 'arrangement'])])
            ->get()
            ->keyBy('driver_id');

        return $people->map(function (Employee $employee) use ($sheet, $holding, $closed): array {
            $contract = $employee->contractOn($closed->end, PayrollScope::Crew);
            $basis = $contract?->pay_basis ?? PayBasis::PerTrip;
            $held = $holding->get($employee->driver_id);
            $worked = $sheet[$employee->getKey()] ?? ['trips' => 0, 'days' => 0];

            return [
                'employee_id' => $employee->getKey(),
                'driver_id' => $employee->driver_id,
                'employee_no' => $employee->employee_no,
                'name' => trim($employee->first_name.' '.$employee->last_name),
                'role' => $employee->driver?->role?->value ?? 'driver',
                'role_label' => $employee->driver?->role?->label() ?? 'Driver',
                'status' => $employee->status?->value,
                'pay_basis' => $basis->value,
                'pay_basis_label' => $basis->label(),
                'rate_cents' => (int) ($contract?->amount_cents ?? 0),
                'holding_plate' => $held?->vehicle?->plate,
                'holding_arrangement_label' => $held?->vehicle?->terms()->label(),
                'holding_since' => $held?->from_date?->toDateString(),
                'last_cutoff' => [
                    'label' => $closed->label(),
                    'trips' => $worked['trips'],
                    'days' => $worked['days'],
                ],
            ];
        })->values()->all();
    }

    /** @return list<array<string, mixed>> */
    public function tripsForCutoff(Carbon $from, Carbon $to): array
    {
        $period = PayrollCalendar::for($this->tenant->company())->matching($from, $to);
        abort_if($period === null, 422, 'Choose one company payroll cutoff.');

        $query = Trip::query()->where('status', StatusValue::Delivered->value);

        return $this->duringTripDates($query, $period->start, $period->end)
            ->with([
                'driver' => static fn ($driver) => $driver->withTrashed()->select('id', 'name'),
                'helpers' => static fn ($helpers) => $helpers->withTrashed()->select('drivers.id', 'drivers.name'),
                'vehicle:id,plate', 'truckerVehicle:id,plate', 'deliveryLog:id,trip_id,delivered_at',
            ])
            ->get()
            ->map(function (Trip $trip): array {
                $shares = $trip->crewPayShares();

                return [
                    'id' => $trip->id,
                    'reference' => $trip->reference,
                    'on' => $this->dayOf($trip)->toDateString(),
                    'origin' => $trip->origin,
                    'destination' => $trip->destination,
                    'plate' => $trip->truckerVehicle?->plate ?? $trip->vehicle?->plate,
                    'driver' => $trip->driver === null ? null : [
                        'id' => $trip->driver_id,
                        'name' => $trip->driver->name,
                        'salary_cents' => $shares[$trip->driver_id]['salary_cents'] ?? null,
                    ],
                    'helpers' => $trip->helpers->where('id', '!=', $trip->driver_id)->map(fn ($helper): array => [
                        'id' => $helper->id,
                        'name' => $helper->name,
                        'salary_cents' => $shares[$helper->id]['salary_cents'],
                    ])->values()->all(),
                ];
            })->sortBy([['on', 'desc'], ['reference', 'desc']])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    public function salariesForCutoff(Carbon $from, Carbon $to, bool $driversOnly = false): array
    {
        $period = PayrollCalendar::for($this->tenant->company())->matching($from, $to);
        abort_if($period === null, 422, 'Choose one company payroll cutoff.');

        $people = Employee::query()->withTrashed()
            ->whereHas('driver', fn ($driver) => $driver->withTrashed()
                ->where('employment', CrewEmployment::Company->value)
                ->when($driversOnly, fn ($query) => $query->where('role', CrewRole::Driver->value)))
            ->with(['driver' => fn ($driver) => $driver->withTrashed(), 'contracts' => fn ($contracts) => $contracts->inForceOn($period->end)])
            ->orderBy('last_name')->orderBy('first_name')->get();

        if ($people->isEmpty()) {
            return [];
        }

        $positions = Position::query()->whereKey($people->flatMap(
            fn (Employee $employee) => [$employee->position_id, ...($employee->additional_position_ids ?? [])],
        )->filter()->unique()->values()->all())->get()->keyBy('id');
        $driverIds = $people->pluck('driver_id')->all();
        $trips = $this->tripsFor($people->modelKeys(), $driverIds, $period->start, $period->end, includeHelpers: ! $driversOnly);
        $paid = $this->settledTrips($people->modelKeys(), $trips->modelKeys());
        $history = collect($paid)->map(fn (array $links): Collection => collect($links)->whereNotNull('share'));
        $settledDriverIds = array_fill_keys($history->flatMap(
            fn (Collection $links): array => $links->where('share.seat', 'driver')->keys()->all(),
        )->all(), true);
        $byCrew = [];
        foreach ($trips->where('status', StatusValue::Delivered) as $trip) {
            if ($trip->driver_id !== null && ! isset($settledDriverIds[$trip->id])) {
                $byCrew[$trip->driver_id][] = $trip;
            }

            if (! $driversOnly) {
                foreach ($trip->helperIds() as $helperId) {
                    $byCrew[$helperId][] = $trip;
                }
            }
        }
        $byId = $trips->keyBy('id')->toBase();
        $spans = $this->hiredOut->spansFor($driverIds, $period->start, $period->end);
        $settings = PayrollDeductionSettings::for($this->tenant->company());
        $martConversion = ! $settings['crew_loan_term'] && $settings['mart_loan_term'] !== null;
        $run = $this->crewRunQuery($period->start, $period->end)
            ->whereDate('period_start', $period->start->toDateString())
            ->whereDate('period_end', $period->end->toDateString())
            ->with('lines.martLoanTransition')
            ->when($martConversion, fn ($query) => $query->with('lines.components'))
            ->first();
        $lines = $run?->lines->keyBy('employee_id') ?? collect();
        $withoutPayroll = array_values(array_diff($people->modelKeys(), $lines->keys()->all()));
        $scheduledDebt = $withoutPayroll === [] ? collect() : $this->debtRecovery->due(
            $run ?? new PayRun(['scope' => PayrollScope::Crew->value, 'period_end' => $period->end]),
            $withoutPayroll,
        );
        $outstanding = $this->storeCredit->balances($people->modelKeys());
        $through = $run && ! $run->isDraft() ? $period->end->toDateString() : $this->storeCredit->payrollDate();
        $cutoffBalances = $this->storeCredit->available($people->modelKeys(), $through, reservations: false);

        return $people->map(function (Employee $employee) use ($positions, $period, $byCrew, $paid, $history, $byId, $spans, $run, $lines, $driversOnly, $outstanding, $cutoffBalances, $martConversion, $scheduledDebt): ?array {
            $driverId = $employee->driver_id;
            $linked = $paid[$employee->getKey()] ?? [];
            $contract = $employee->contractOn($period->end, PayrollScope::Crew);
            $basis = $contract?->pay_basis ?? PayBasis::PerTrip;
            $rate = (int) ($contract?->amount_cents ?? 0);
            $linkedTrips = $history->get($employee->getKey(), collect());
            $rows = collect($byCrew[$driverId] ?? [])->concat($byId->only($linkedTrips->keys()->all()))->unique('id')
                ->map(fn (Trip $trip): array => $this->tripRow($trip, $driverId, $spans[$driverId] ?? [], $linked, $basis, $rate))
                ->when($driversOnly, fn (Collection $rows) => $rows->where('seat', 'driver'))
                ->sortBy([['on', 'asc'], ['reference', 'asc']])->values();
            $line = $lines->get($employee->getKey());
            $cutoffBalance = $cutoffBalances[$employee->id] ?? 0;

            if (($employee->trashed() || $employee->driver->trashed()) && $rows->isEmpty() && $line === null) {
                return null;
            }

            $roles = $positions->only([$employee->position_id, ...($employee->additional_position_ids ?? [])])
                ->toBase()->map(fn (Position $position) => $position->crewRole()?->value)->filter()->unique()->values();

            return [
                'employee_id' => $employee->getKey(),
                'driver_id' => $driverId,
                'active_employee' => $employee->isActive() && ! $employee->trashed() && ! $employee->driver->trashed(),
                'crew_roles' => $roles->isEmpty() ? [$employee->driver->role->value] : $roles->all(),
                'employee_no' => $employee->employee_no,
                'name' => trim($employee->first_name.' '.$employee->last_name),
                'role_label' => $employee->driver->role?->label() ?? 'Driver',
                'pay_basis_label' => $basis->label(),
                'trips' => $rows->all(),
                'recorded_cents' => $rows->whereNotNull('salary_cents')->isEmpty() ? null : (int) $rows->sum('salary_cents'),
                'trip_pay_cents' => $basis === PayBasis::PerTrip ? (int) $rows->sum('pay_cents') : null,
                'scheduled_debt_due_cents' => $scheduledDebt->get($employee->id)?->sum(
                    fn ($deduction): int => $deduction->amount_cents - (int) $deduction->collected_cents,
                ) ?? 0,
                'mart' => [
                    'cutoff_balance_cents' => $cutoffBalance,
                    'later_balance_cents' => max(0, ($outstanding[$employee->id] ?? 0) - $cutoffBalance),
                    'deduction_cents' => $line?->store_deduction_cents ?? 0,
                    'pending_transfer_cents' => $martConversion && $run?->isDraft()
                        ? ($line?->pendingMartTransferCents($cutoffBalance) ?? 0) : ($run?->isDraft() && ! $line?->issuedAtSetup() ? ($line?->crew_loan['mart_cents'] ?? 0) : 0),
                    'transferred_cents' => $line?->martLoanTransition?->principal_cents ?? 0,
                ],
                'run' => $line === null ? null : [
                    'reference' => $run->reference, 'status' => $run->status,
                    'basic_cents' => $line->basic_cents, 'net_cents' => $line->net_cents,
                ],
            ];
        })->filter()->values()->all();
    }

    /** @return array<string, mixed> */
    public function forEmployee(Employee $employee, Carbon $from, Carbon $to): array
    {
        $calendar = PayrollCalendar::for($this->tenant->company());
        $driverId = $employee->driver_id;

        $periods = $this->periodsBetween($calendar, $from, $to);
        $start = $periods === [] ? $from : $periods[0]->start;
        $end = $periods === [] ? $to : end($periods)->end;

        $spans = $driverId === null ? [] : ($this->hiredOut->spansFor([$driverId], $start, $end)[$driverId] ?? []);
        $trips = $driverId === null ? collect() : $this->tripsFor([$employee->getKey()], [$driverId], $start, $end);
        $sheet = $driverId === null ? collect() : $this->sheetFor($driverId, $start, $end);
        $runs = $this->crewRunsFor($employee, $start, $end);
        $cutoffDates = array_fill_keys(array_map(static fn (PayPeriod $period): string => $period->start->toDateString().':'.$period->end->toDateString(), $periods), true);
        $historicalRuns = $runs->filter(static fn (PayRun $run): bool => ! isset($cutoffDates[$run->period_start->toDateString().':'.$run->period_end->toDateString()]))
            ->sortByDesc('period_start')
            ->map(fn (PayRun $run): array => [
                'start' => $run->period_start->toDateString(),
                'end' => $run->period_end->toDateString(),
                'label' => PayPeriod::formatRange($run->period_start, $run->period_end),
                ...$this->runSummary($run, $run->lines->first()),
            ])->values()->all();
        $settled = $this->settledTrips([$employee->getKey()], $trips->pluck('id')->all())[$employee->getKey()] ?? [];

        $cutoffs = [];

        foreach ($periods as $period) {
            $contract = $employee->contractOn($period->end, PayrollScope::Crew);
            $basis = $contract?->pay_basis ?? PayBasis::PerTrip;
            $rate = (int) ($contract?->amount_cents ?? 0);

            $inside = static fn (Carbon $day): bool => $day->between($period->start->copy()->startOfDay(), $period->end->copy()->endOfDay());

            $tripRows = $trips
                ->filter(fn (Trip $trip): bool => $inside($this->dayOf($trip)))
                ->map(fn (Trip $trip): array => $this->tripRow($trip, $driverId, $spans, $settled, $basis, $rate))
                ->sortBy('on')
                ->values();

            $dayRows = $sheet
                ->filter(fn (array $row): bool => $inside(Carbon::parse($row['on'])))
                ->map(function (array $row) use ($spans): array {
                    $withheld = HiredOutCrew::covers($spans, Carbon::parse($row['on']));

                    return [...$row, 'counted' => ! $withheld];
                })
                ->sortBy('on')
                ->values();

            $countedTrips = $tripRows->where('counted', true)->count();
            $countedDays = $dayRows->where('counted', true)->pluck('on')->unique()->count();
            $recordedSalary = (int) $tripRows->where('counted', true)->sum('salary_cents');
            $heldWhole = HiredOutCrew::coversWhole($spans, $period->start, $period->end);

            $expected = match ($basis) {
                PayBasis::PerTrip => (int) $tripRows->sum('pay_cents'),
                PayBasis::Daily => $countedDays * $rate,
                default => $heldWhole ? 0 : MonthlyShare::forRun($rate, $period->index, $period->count),
            };

            $run = $runs->first(fn (PayRun $candidate): bool => $candidate->period_start->isSameDay($period->start)
                && $candidate->period_end->isSameDay($period->end));
            $line = $run?->lines->first(fn (PayRunLine $line): bool => $line->employee_id === $employee->getKey());

            $cutoffs[] = [
                'label' => $period->label(),
                'short' => $period->short(),
                'start' => $period->start->toDateString(),
                'end' => $period->end->toDateString(),
                'pay_basis' => $basis->value,
                'pay_basis_label' => $basis->label(),
                'rate_cents' => $rate,
                'trips' => $tripRows->all(),
                'sheet_days' => $dayRows->all(),
                'counted_trips' => $countedTrips,
                'withheld_trips' => $tripRows->count() - $countedTrips,
                'counted_days' => $countedDays,
                'expected_cents' => $expected,
                'trip_salary_cents' => $recordedSalary,
                'held_whole_cutoff' => $heldWhole,
                'hired_out' => array_values(array_map(static fn (array $span): array => [
                    'plate' => $span['plate'],
                    'arrangement_label' => $span['arrangement_label'],
                    'from' => $span['from']->toDateString(),
                    'to' => $span['to']->toDateString(),
                ], array_filter($spans, static fn (array $span): bool => $span['from']->lte($period->end) && $span['to']->gte($period->start)))),
                'run' => $run === null ? null : $this->runSummary($run, $line, $expected),
            ];
        }

        $contract = $employee->contractOn($to, PayrollScope::Crew);

        return [
            'employee' => [
                'employee_id' => $employee->getKey(),
                'driver_id' => $driverId,
                'employee_no' => $employee->employee_no,
                'name' => trim($employee->first_name.' '.$employee->last_name),
                'role_label' => $employee->driver?->role?->label() ?? 'Driver',
                'pay_basis' => ($contract?->pay_basis ?? PayBasis::PerTrip)->value,
                'pay_basis_label' => ($contract?->pay_basis ?? PayBasis::PerTrip)->label(),
                'rate_cents' => (int) ($contract?->amount_cents ?? 0),
            ],
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'cutoffs' => array_reverse($cutoffs),
            'historical_runs' => $historicalRuns,
            'totals' => [
                'trips' => array_sum(array_column($cutoffs, 'counted_trips')),
                'withheld_trips' => array_sum(array_column($cutoffs, 'withheld_trips')),
                'days' => array_sum(array_column($cutoffs, 'counted_days')),
                'expected_cents' => array_sum(array_column($cutoffs, 'expected_cents')),
                'trip_salary_cents' => array_sum(array_column($cutoffs, 'trip_salary_cents')),
            ],
        ];
    }

    /** @return list<PayPeriod> */
    private function periodsBetween(PayrollCalendar $calendar, Carbon $from, Carbon $to): array
    {
        return $calendar->between($from, $to);
    }

    /** @return Collection<int, Trip> */
    private function tripsFor(array $employeeIds, array $driverIds, Carbon $from, Carbon $to, bool $includeHelpers = true): Collection
    {
        $settled = PayRunLineTrip::query()->settled()->whereIn('employee_id', $employeeIds)->select('trip_id');

        $query = Trip::query()
            ->where(fn ($query) => $query
                ->whereIn('id', $settled)
                ->orWhere(fn ($current) => $current->where('status', StatusValue::Delivered->value)
                    ->where(fn ($crew) => $crew->whereIn('driver_id', $driverIds)
                        ->when($includeHelpers, fn ($query) => $query->orWhereHas('helpers', fn ($helper) => $helper->withTrashed()->whereIn('drivers.id', $driverIds))))));

        return $this->duringTripDates($query, $from, $to)
            ->with([
                'helpers' => static fn ($helpers) => $helpers->withTrashed()->select('drivers.id'),
                'vehicle:id,plate', 'truckerVehicle:id,plate', 'deliveryLog:id,trip_id,delivered_at',
            ])
            ->get();
    }

    private function duringTripDates(Builder $query, Carbon $from, Carbon $to): Builder
    {
        $dates = [$from->copy()->startOfDay(), $to->copy()->endOfDay()];

        return $query->where(fn ($query) => $query
            ->whereHas('deliveryLog', fn ($log) => $log->whereBetween('delivered_at', $dates))
            ->orWhere(fn ($noProof) => $noProof->whereDoesntHave('deliveryLog', fn ($log) => $log->whereNotNull('delivered_at'))
                ->whereBetween('scheduled_at', $dates)));
    }

    /** @return Collection<int, array{on: string, truck: string|null, salary_cents: int, seat: string}> */
    private function sheetFor(string $driverId, Carbon $from, Carbon $to): Collection
    {
        return LedgerEntry::query()
            ->whereDate('date', '>=', $from->toDateString())
            ->whereDate('date', '<=', $to->toDateString())
            ->where(fn ($query) => $query
                ->where('driver_id', $driverId)
                ->orWhereHas('helpers', fn ($line) => $line->where('driver_id', $driverId)))
            ->with(['helpers:id,ledger_entry_id,driver_id,salary_cents', 'truck:id,label,plate'])
            ->withPostedTripDriverSalary()
            ->get()
            ->map(function (LedgerEntry $row) use ($driverId): array {
                $asDriver = $row->driver_id === $driverId;
                $helper = $asDriver ? null : $row->helpers->firstWhere('driver_id', $driverId);

                return [
                    'on' => $row->date->toDateString(),
                    'truck' => $row->truck?->label ?? $row->truck?->plate,
                    'salary_cents' => $asDriver ? $row->manualDriverSalaryCents() : (int) ($helper?->salary_cents ?? 0),
                    'seat' => $asDriver ? 'driver' : 'helper',
                ];
            });
    }

    /** @return Collection<int, PayRun> */
    private function crewRunsFor(Employee $employee, Carbon $from, Carbon $to): Collection
    {
        return $this->crewRunQuery($from, $to)
            ->with(['lines' => fn ($lines) => $lines->where('employee_id', $employee->getKey())->with('components')])
            ->get();
    }

    private function crewRunQuery(Carbon $from, Carbon $to): Builder
    {
        return PayRun::query()
            ->ofScope(PayrollScope::Crew)
            ->whereDate('period_end', '>=', $from->toDateString())
            ->whereDate('period_start', '<=', $to->toDateString());
    }

    /** @return array<string, mixed> */
    private function runSummary(PayRun $run, ?PayRunLine $line, ?int $expected = null): array
    {
        return [
            'id' => $run->id,
            'reference' => $run->reference,
            'status' => $run->status,
            'on_run' => $line !== null,
            'basic_cents' => $line?->basic_cents,
            'gross_cents' => $line?->gross_cents,
            'deductions_cents' => $line?->deductions_cents,
            'deductions' => $line === null ? [] : $this->deductionsFor($line),
            'net_cents' => $line?->net_cents,
            'trips' => $line?->trips,
            'days_worked' => $line?->days_worked,
            'agrees' => $line === null || $expected === null ? null : (int) $line->basic_cents === $expected,
        ];
    }

    /** @return list<array{label: string, amount_cents: int}> */
    public function deductionsFor(PayRunLine $line): array
    {
        $amounts = [
            ['label' => 'SSS', 'amount_cents' => $line->sss_cents],
            ['label' => 'PhilHealth', 'amount_cents' => $line->philhealth_cents],
            ['label' => 'Pag-IBIG', 'amount_cents' => $line->pagibig_cents],
            ['label' => 'Withholding tax', 'amount_cents' => $line->withholding_tax_cents],
            ['label' => 'Store credit', 'amount_cents' => $line->store_deduction_cents],
            ['label' => $line->deduction_note ?: 'Other deductions', 'amount_cents' => $line->other_deductions_cents],
            ...$line->components->where('kind', PayComponentKind::Deduction)->map(static fn ($component): array => [
                'label' => $component->name, 'amount_cents' => $component->amount_cents,
            ])->all(),
        ];

        return array_values(array_filter($amounts, static fn (array $deduction): bool => $deduction['amount_cents'] > 0));
    }

    /**
     * @param  string[]  $tripIds
     * @return array<string, array<string, array{reference: string, status: string, share: ?array{seat: string, salary_cents: ?int}}>>
     */
    private function settledTrips(array $employeeIds, array $tripIds): array
    {
        if ($tripIds === []) {
            return [];
        }

        $paid = [];

        PayRunLineTrip::query()
            ->whereIn('employee_id', $employeeIds)
            ->whereIn('trip_id', $tripIds)
            ->with('line.payRun:id,reference,status')
            ->get()
            ->each(function (PayRunLineTrip $link) use (&$paid): void {
                $run = $link->line?->payRun;

                if ($run === null) {
                    return;
                }

                $current = $paid[$link->employee_id][$link->trip_id] ?? null;

                if ($current === null || $run->status !== PayRun::DRAFT) {
                    $paid[$link->employee_id][$link->trip_id] = [
                        'reference' => $run->reference,
                        'status' => $run->status,
                        'share' => $run->status === PayRun::DRAFT || $link->seat === null ? null : [
                            'seat' => $link->seat, 'salary_cents' => $link->salary_cents,
                        ],
                    ];
                }
            });

        return $paid;
    }

    private function tripRow(Trip $trip, ?string $driverId, array $spans, array $settled, PayBasis $basis, int $rate): array
    {
        $day = $this->dayOf($trip);
        $paidOn = $settled[$trip->getKey()] ?? null;
        $share = $paidOn['share'] ?? ($trip->crewPayShares()[$driverId] ?? null);
        $salary = $share['salary_cents'] ?? null;
        $withheld = HiredOutCrew::covers($spans, $day) && ! HiredOutCrew::hasRecordedTripPay($basis, $salary);
        $held = $withheld ? $this->spanOn($spans, $day) : null;

        return [
            'id' => $trip->id,
            'reference' => $trip->reference,
            'on' => $day->toDateString(),
            'origin' => $trip->origin,
            'destination' => $trip->destination,
            'plate' => $trip->truckerVehicle?->plate ?? $trip->vehicle?->plate,
            'seat' => $share['seat'] ?? ($trip->driver_id === $driverId ? 'driver' : 'helper'),
            'salary_cents' => $salary,
            'pay_cents' => $basis === PayBasis::PerTrip && ! $withheld ? ($salary ?? $rate) : null,
            'driver_allowance_cents' => (int) $trip->driver_allowance_cents,
            'helper_allowance_cents' => (int) $trip->helper_allowance_cents,
            'counted' => ! $withheld,
            'withheld_reason' => $held === null ? null : sprintf(
                'Assigned to %s (%s) %s–%s',
                $held['plate'] ?? 'a hired truck',
                $held['arrangement_label'],
                $held['from']->format('j M'),
                $held['to']->format('j M'),
            ),
            'paid_on_run' => $paidOn['reference'] ?? null,
            'paid_on_run_status' => $paidOn['status'] ?? null,
            'start_odometer_km' => $trip->start_odometer_km,
            'end_odometer_km' => $trip->end_odometer_km,
        ];
    }

    private function dayOf(Trip $trip): Carbon
    {
        return Carbon::parse($trip->deliveryLog?->delivered_at ?? $trip->scheduled_at);
    }

    /**
     * @param  list<array{from: Carbon, to: Carbon, plate: string|null, arrangement_label: string}>  $spans
     * @return array{from: Carbon, to: Carbon, plate: string|null, arrangement_label: string}|null
     */
    private function spanOn(array $spans, Carbon $day): ?array
    {
        foreach ($spans as $span) {
            if ($span['from']->lte($day) && $span['to']->gte($day)) {
                return $span;
            }
        }

        return null;
    }
}
