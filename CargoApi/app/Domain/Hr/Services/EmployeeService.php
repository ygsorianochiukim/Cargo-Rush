<?php

declare(strict_types=1);

namespace App\Domain\Hr\Services;

use App\Domain\Driver\Models\Driver;
use App\Domain\Hr\DTO\EmployeeData;
use App\Domain\Hr\DTO\LicenceData;
use App\Domain\Hr\Models\Contract;
use App\Domain\Hr\Models\Employee;
use App\Domain\Hr\Repositories\EmployeeRepository;
use App\Domain\Identity\Models\Position;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\CrewRole;
use App\Domain\Shared\Enums\EmploymentType;
use App\Domain\Shared\Enums\PayBasis;
use App\Domain\Shared\Enums\PayrollScope;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Repositories\Repository;
use App\Domain\Shared\Services\CrudService;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmployeeService extends CrudService
{
    public function __construct(
        private readonly EmployeeRepository $employees,
        private readonly PhotoStore $photos,
        private readonly ContractService $contracts,
        private readonly StaffAccountService $accounts,
    ) {}

    protected function repository(): Repository
    {
        return $this->employees;
    }

    public function register(EmployeeData $data, ?UploadedFile $photo, ?LicenceData $licence = null): Employee
    {
        $attributes = $data->persistable();
        $attributes['photo_path'] = $this->photos->store($photo, 'employees');

        return DB::transaction(function () use ($attributes, $data, $licence): Employee {
            Company::query()->whereKey(app(Tenant::class)->id())->lockForUpdate()->firstOrFail();
            if (empty($attributes['employee_no'])) {
                $attributes['employee_no'] = $this->employees->nextEmployeeNo();
            }

            $attributes = $this->withPositionLabel($this->withoutRepeatedPosition($attributes));
            $employee = Employee::create($attributes)->refresh();
            $this->linkDriverRecord($employee, $licence);
            $this->savePayrollContracts($employee->refresh(), $data);

            return $employee->refresh();
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function withPositionLabel(array $attributes): array
    {
        if (empty($attributes['position_id'])) {
            return $attributes;
        }

        $position = Position::find($attributes['position_id']);

        if ($position !== null) {
            $attributes['position'] = $position->name;
        }

        return $attributes;
    }

    private function withoutRepeatedPosition(array $attributes, ?Employee $employee = null): array
    {
        if (array_key_exists('additional_position_ids', $attributes) || array_key_exists('position_id', $attributes)) {
            $primary = array_key_exists('position_id', $attributes) ? $attributes['position_id'] : $employee?->position_id;
            $additional = $attributes['additional_position_ids'] ?? $employee?->additional_position_ids ?? [];
            $attributes['additional_position_ids'] = array_values(array_filter(
                $additional,
                static fn (string $id): bool => $id !== $primary,
            ));
        }

        return $attributes;
    }

    private function savePayrollContracts(Employee $employee, EmployeeData $data, ?Carbon $editedOn = null, bool $positionChanged = false): void
    {
        $primary = $employee->primaryPayrollScope();
        $terms = $data->contractTerms($primary) ?? $data->contractTerms();
        if ($terms !== null || $editedOn === null || $positionChanged) {
            $this->openingContract($employee, $primary, $terms, $editedOn);
        }

        $secondary = $primary === PayrollScope::Office ? PayrollScope::Crew : PayrollScope::Office;
        $terms = $data->contractTerms($secondary);
        if ($employee->payrollPosition($secondary) === null) {
            if ($terms !== null) {
                throw ValidationException::withMessages([
                    $secondary->value.'_pay' => 'Add a position on this payroll before entering its pay.',
                ]);
            }

            return;
        }

        if ($terms !== null || ! $employee->contractsForPayroll($secondary)->exists()) {
            $this->openingContract($employee, $secondary, $terms, $editedOn);
        }
    }

    /** @param array{pay_basis: ?PayBasis, amount_cents: ?int, effective_from: ?string}|null $terms */
    private function openingContract(Employee $employee, PayrollScope $scope, ?array $terms, ?Carbon $from): ?Contract
    {
        $type = $employee->employment_type ?? EmploymentType::Regular;

        $position = $employee->payrollPosition($scope);

        if ($terms === null) {
            return $position === null
                ? null
                : $this->contracts->openFromPosition($employee, $position, $from ?? $employee->hired_on, scope: $scope);
        }

        $current = $employee->contractOn(scope: $scope);

        $basis = $terms['pay_basis']
            ?? $current?->pay_basis
            ?? $position?->pay_basis
            ?? PayBasis::Monthly;

        $amount = $terms['amount_cents']
            ?? $current?->amount_cents
            ?? $position?->amountFor($type);

        if ($amount === null || ($amount === 0 && $current === null && ! $basis->countsWork())) {
            return null;
        }

        $defaultDate = $from === null ? $employee->hired_on : ($scope === $employee->primaryPayrollScope() ? null : $from);

        return $this->contracts->open(
            $employee,
            $basis,
            (int) $amount,
            $terms['effective_from'] ?? $defaultDate,
            'Agreed with the office.',
            $type,
            scope: $scope,
        );
    }

    public function edit(
        Employee $employee,
        EmployeeData $data,
        ?UploadedFile $photo,
        ?LicenceData $licence = null,
    ): Employee {
        $attributes = $data->persistable();

        if ($photo !== null) {
            $attributes['photo_path'] = $this->photos->replace($employee->photo_path, $photo, 'employees');
        }

        return DB::transaction(function () use ($employee, $attributes, $data, $licence): Employee {
            Company::query()->whereKey($employee->company_id)->lockForUpdate()->firstOrFail();
            $employee->refresh();
            $previousScope = $employee->primaryPayrollScope();
            $positionChanged = array_key_exists('position_id', $attributes)
                && $attributes['position_id'] !== $employee->position_id;

            $attributes = $this->withPositionLabel($this->withoutRepeatedPosition($attributes, $employee));
            $employee->update($attributes);
            if (! $employee->isActive() && $employee->user !== null) {
                $this->accounts->revokeSessions($employee->user);
            }

            $nameGiven = $data->first_name !== null || $data->last_name !== null;
            $contactGiven = array_key_exists('contact', $attributes);
            $this->syncAccount($employee, $nameGiven, $contactGiven);
            $this->linkDriverRecord($employee->refresh(), $licence, $nameGiven, $contactGiven);
            $employee->refresh();
            $primary = $employee->primaryPayrollScope();
            $startPositionPay = $positionChanged && ($primary === $previousScope || ! $employee->contractsForPayroll($primary)->exists());
            $this->savePayrollContracts($employee, $data, Carbon::now(), $startPositionPay);

            return $employee->refresh();
        }, 3);
    }

    public function enrolCrew(Driver $driver): Employee
    {
        $existing = Employee::query()->where('driver_id', $driver->id)->first();

        if ($existing !== null) {
            return $existing;
        }

        $position = Position::query()->where('key', $driver->role->value)->first();
        [$first, $last] = $this->splitName($driver->name);

        $userTaken = $driver->user_id === null
            || Employee::withTrashed()->where('user_id', $driver->user_id)->exists();

        $employee = Employee::create([
            'employee_no' => $this->employees->nextEmployeeNo(),
            'first_name' => $first,
            'last_name' => $last,
            'position' => $position?->name ?? $driver->role->label(),
            'position_id' => $position?->id,
            'employment_type' => EmploymentType::Probationary->value,
            'status' => StatusValue::Active->value,
            'hired_on' => Carbon::today()->toDateString(),
            'birth_date' => $driver->birth_date,
            'contact' => $driver->contact ?? '',
            'driver_id' => $driver->id,
            'user_id' => $userTaken ? null : $driver->user_id,
        ])->refresh();

        if ($position !== null) {
            $this->contracts->openFromPosition($employee, $position, $employee->hired_on);
        }

        return $employee;
    }

    public function syncCrew(Driver $driver, bool $nameGiven, bool $contactGiven): void
    {
        $employee = Employee::query()->where('driver_id', $driver->id)->first();

        if ($employee === null) {
            $this->enrolCrew($driver);

            return;
        }

        if ($driver->company_id !== $employee->company_id || ($driver->user_id && $driver->user_id !== $employee->user_id)) {
            return;
        }

        if ($nameGiven && $driver->name !== $employee->fullName()) {
            [$employee->first_name, $employee->last_name] = $this->splitName($driver->name);
        }
        if ($contactGiven) {
            $employee->contact = $driver->contact ?? '';
        }

        if ($employee->isDirty()) {
            $employee->save();
        }

        if ($employee->user?->usesInternalDriverLogin()) {
            $this->syncAccount($employee, $nameGiven, $contactGiven);
        }
    }

    private function syncAccount(Employee $employee, bool $nameGiven, bool $contactGiven): void
    {
        $user = $employee->user;
        if (! $user || $user->company_id !== $employee->company_id) {
            return;
        }
        if ($nameGiven) {
            $user->name = $employee->fullName();
        }
        if ($contactGiven && $user->usesInternalDriverLogin()) {
            $user->phone = $employee->contact === '' ? null : $employee->contact;
        }
        if ($user->isDirty(['name', 'phone'])) {
            $user->save();
        }
    }

    public function syncFromCrewAccount(User $user): void
    {
        $employee = $user->employee()->where('company_id', $user->company_id)->first();
        if (! $employee || $employee->contactLoginRole()?->value !== $user->role) {
            return;
        }

        $nameChanged = $user->wasChanged('name');
        $phoneChanged = $user->wasChanged('phone');
        if ($nameChanged && $employee->fullName() !== $user->name) {
            [$employee->first_name, $employee->last_name] = $this->splitName($user->name);
        }
        if ($phoneChanged) {
            $employee->contact = $user->phone ?? '';
        }
        if ($employee->isDirty()) {
            $employee->save();
        }
        $this->syncFleetProfile($employee, $nameChanged, $phoneChanged);
    }

    private function syncFleetProfile(Employee $employee, bool $nameGiven, bool $contactGiven): void
    {
        $driver = $employee->driver;
        if (! $driver || $driver->company_id !== $employee->company_id
            || ($driver->user_id && $driver->user_id !== $employee->user_id)) {
            return;
        }
        if ($nameGiven) {
            $driver->name = $employee->fullName();
        }
        if ($contactGiven) {
            $driver->contact = $employee->contact === '' ? null : $employee->contact;
        }
        if ($driver->isDirty()) {
            $driver->save();
        }
    }

    /** @return array{0: string, 1: string} */
    private function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];

        if (count($parts) < 2) {
            return [trim($name), ''];
        }

        $last = array_pop($parts);

        return [implode(' ', $parts), $last];
    }

    private function linkDriverRecord(Employee $employee, ?LicenceData $licence, bool $nameGiven = true, bool $contactGiven = true): void
    {
        $role = $employee->assignedCrewRole();
        $this->syncFleetProfile($employee, $nameGiven, $contactGiven);

        if ($role === CrewRole::Helper) {
            if ($employee->driver_id === null) {
                $this->linkHelperRecord($employee);
            }

            return;
        }

        if ($role !== CrewRole::Driver || $licence === null || ! $licence->hasLicence()) {
            return;
        }

        $details = array_filter([
            'licence_no' => $licence->licence_no,
            'licence_expiry' => $licence->licence_expiry,
        ], static fn (?string $value): bool => $value !== null && $value !== '');

        if ($employee->driver !== null) {
            $employee->driver->update([...$details, 'role' => CrewRole::Driver->value]);

            return;
        }

        $existing = Driver::query()->where('licence_no', $licence->licence_no)->first();

        $driver = $existing ?? Driver::create([
            ...$details,
            'role' => CrewRole::Driver->value,
            'name' => $employee->fullName(),
            'contact' => $employee->contact,
            'status' => StatusValue::Available->value,
        ]);

        if ($existing !== null) {
            $existing->update($details);
        }

        if ($driver->user_id === null && $employee->user?->usesInternalDriverLogin()
            && ! $driver->employee()->whereKeyNot($employee->id)->exists()) {
            $driver->update(['user_id' => $employee->user_id]);
        }

        $employee->update(['driver_id' => $driver->id]);
    }

    private function linkHelperRecord(Employee $employee): void
    {
        $driver = Driver::create([
            'role' => CrewRole::Helper->value,
            'name' => $employee->fullName(),
            'contact' => $employee->contact,
            'status' => StatusValue::Available->value,
        ]);

        $employee->update(['driver_id' => $driver->id]);
    }

    /** @return array<string, mixed> */
    public function overview(): array
    {
        $byStatus = $this->employees->headcountByStatus();
        $byPosition = $this->employees->countsByPosition();

        arsort($byPosition);

        return [
            'headcount' => array_sum($byStatus),
            'active' => $byStatus['active'] ?? 0,
            'inactive' => $byStatus['inactive'] ?? 0,
            'by_position' => array_map(
                static fn (string $position, int $count): array => [
                    'position' => $position,
                    'count' => $count,
                ],
                array_keys($byPosition),
                array_values($byPosition),
            ),
            'without_account' => $this->employees->all(['has_account' => false])->count(),
        ];
    }

    public function photoUrl(?string $path): ?string
    {
        return $this->photos->url($path);
    }
}
