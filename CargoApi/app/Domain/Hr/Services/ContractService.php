<?php

declare(strict_types=1);

namespace App\Domain\Hr\Services;

use App\Domain\Hr\Models\Contract;
use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\Position;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Services\PayrollService;
use App\Domain\Shared\Enums\CrewEmployment;
use App\Domain\Shared\Enums\EmploymentType;
use App\Domain\Shared\Enums\PayBasis;
use App\Domain\Shared\Enums\PayrollScope;
use App\Domain\Tenancy\Models\Company;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class ContractService
{
    public function __construct(private readonly PayrollService $payroll) {}

    public function open(
        Employee $employee,
        PayBasis $basis,
        int $amountCents,
        Carbon|string|null $effectiveFrom = null,
        ?string $reason = null,
        ?EmploymentType $tier = null,
        ?User $author = null,
        ?PayrollScope $scope = null,
    ): Contract {
        $scope ??= $employee->primaryPayrollScope();

        return DB::transaction(function () use ($employee, $basis, $amountCents, $effectiveFrom, $reason, $tier, $author, $scope): Contract {
            $officeSalary = $scope === PayrollScope::Office && $basis === PayBasis::Monthly && $amountCents > 0
                && $employee->isOfficePayrollStaff();
            $crewPay = $scope === PayrollScope::Crew && ($amountCents > 0 || $basis === PayBasis::PerTrip)
                && $employee->driver?->employment === CrewEmployment::Company;
            if ($officeSalary || $crewPay) {
                Company::query()->whereKey($employee->company_id)->lockForUpdate()->firstOrFail();
                if ($officeSalary && $effectiveFrom === null
                    && $employee->contractsForPayroll($scope)->where('amount_cents', '>', 0)->lockForUpdate()->first(['id']) === null) {
                    $effectiveFrom = $employee->hired_on;
                }
            }

            $contract = Contract::create([
                'employee_id' => $employee->getKey(),
                'payroll_scope' => $scope->value,
                'pay_basis' => $basis->value,
                'tier' => ($tier ?? $employee->employment_type ?? EmploymentType::Regular)->tier()->value,
                'amount_cents' => max(0, $amountCents),
                'effective_from' => Carbon::parse($effectiveFrom ?? Carbon::now())->toDateString(),
                'reason' => $reason,
                'created_by' => $author?->getKey(),
            ]);
            $employee->unsetRelation('contracts');

            if (($officeSalary || $crewPay) && $employee->isActive()) {
                $this->payroll->fillMissingSalary($employee, $contract->effective_from, $scope);
            }

            return $contract->refresh();
        }, 3);
    }

    public function openFromPosition(
        Employee $employee,
        Position $position,
        Carbon|string|null $effectiveFrom = null,
        ?User $author = null,
        ?PayrollScope $scope = null,
    ): ?Contract {
        $type = $employee->employment_type ?? EmploymentType::Regular;
        $starting = $position->startingPay($type);

        if ($starting === null) {
            return null;
        }

        return $this->open(
            $employee,
            PayBasis::from($starting['pay_basis']),
            $starting['amount_cents'],
            $effectiveFrom ?? $employee->hired_on,
            sprintf('Hired into %s on the %s rate.', $position->name, $type->tier()->label()),
            $type,
            $author,
            $scope,
        );
    }

    public function raise(
        Employee $employee,
        int $amountCents,
        Carbon|string|null $effectiveFrom = null,
        ?string $reason = null,
        ?User $author = null,
    ): Contract {
        $current = $employee->contractOn();

        return $this->open(
            $employee,
            $current?->pay_basis ?? PayBasis::Monthly,
            $amountCents,
            $effectiveFrom,
            $reason,
            $current?->tier,
            $author,
        );
    }
}
