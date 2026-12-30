<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Controllers;

use App\Domain\Hr\Models\Employee;
use App\Domain\Payroll\Models\CrewCutoffDeduction;
use App\Domain\Payroll\Services\PayrollService;
use App\Domain\Payroll\Support\PayPeriod;
use App\Domain\Payroll\Support\PayrollCalendar;
use App\Domain\Payroll\Support\PayrollDeductionSettings;
use App\Domain\Shared\Enums\CrewEmployment;
use App\Domain\Shared\Enums\PayrollScope;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

class CrewCutoffDeductionController extends ApiController
{
    public function index(Request $request, Tenant $tenant): JsonResponse
    {
        return $this->deductions($this->period($request, $tenant), scope: PayrollScope::Crew);
    }

    public function cashAdvances(Request $request, Tenant $tenant): JsonResponse
    {
        return $this->deductions($this->period($request, $tenant), kind: 'cash_advance');
    }

    public function loans(Request $request, Tenant $tenant): JsonResponse
    {
        return $this->deductions($this->period($request, $tenant), kind: 'loan');
    }

    public function employees(): JsonResponse
    {
        $employees = Employee::query()->orderBy('last_name')->orderBy('first_name')->orderBy('id')
            ->get(['id', 'employee_no', 'first_name', 'last_name', 'position'])
            ->map(fn (Employee $employee): array => [
                'employee_id' => $employee->id,
                'employee_no' => $employee->employee_no,
                'name' => trim($employee->first_name.' '.$employee->last_name),
                'role_label' => $employee->position,
            ]);

        return $this->payload($employees->all());
    }

    public function storeCashAdvance(Request $request, Tenant $tenant, Employee $employee, PayrollService $payroll): JsonResponse
    {
        $period = $this->period($request, $tenant);
        $details = $this->details($request);
        $data = $this->attributes($request, $period, ['kind' => 'cash_advance', ...$details]);
        if ($employee->driver_id !== null) {
            abort_unless($employee->driver?->employment === CrewEmployment::Company, 422, 'This employee is outside company payroll.');
        }
        $advance = $payroll->recordCashAdvance($employee, $period, $data);

        return $this->payload($advance->toArray())->setStatusCode(201);
    }

    public function store(Request $request, Tenant $tenant, Employee $employee, PayrollService $payroll): JsonResponse
    {
        abort_unless($employee->driver?->employment === CrewEmployment::Company, 404);
        $period = $this->period($request, $tenant);
        $kind = $request->validate([
            'kind' => ['required', Rule::in(CrewCutoffDeduction::KINDS)],
        ]);
        $details = $this->details($request, $kind['kind'] === 'other');
        $term = $request->validate([
            'loan_term' => ['sometimes', 'required', 'prohibited_unless:kind,loan', 'integer', 'min:1', 'max:'.min(CrewCutoffDeduction::MAX_LOAN_TERM, (int) $details['amount_cents'])],
            'expected_rate_bp' => ['sometimes', 'required', 'prohibited_unless:kind,loan', 'integer', 'min:0', 'max:'.PayrollDeductionSettings::MAX_RATE_BP],
        ]);
        $data = [
            ...$this->attributes($request, $period, [...$kind, ...$details]),
            'employee_id' => $employee->id,
        ];
        $deduction = match (true) {
            $data['kind'] === 'cash_advance' => $payroll->recordCashAdvance($employee, $period, $data),
            isset($term['loan_term']) => $payroll->scheduleCrewLoan($employee, $period, $data, (int) $term['loan_term'], isset($term['expected_rate_bp']) ? (int) $term['expected_rate_bp'] : null),
            default => $payroll->recordCrewDeduction($employee, $period, $data),
        };

        return $this->payload($deduction->toArray())->setStatusCode(201);
    }

    private function deductions(PayPeriod $period, ?PayrollScope $scope = null, ?string $kind = null): JsonResponse
    {
        $deductions = CrewCutoffDeduction::query()
            ->withSum(['payrollComponents as committed_cents' => fn ($query) => $query->committed()], 'amount_cents')
            ->with('employee:id,driver_id,first_name,last_name,position')
            ->when($scope !== null, fn ($query) => $query->where('payroll_scope', $scope->value))
            ->when($kind !== null, fn ($query) => $query->where('kind', $kind)
                ->with('disbursement:deduction_id,funding_source,budget_subcategory'))
            ->whereBetween('period_end', [$period->start->toDateString(), $period->end->toDateString()])
            ->latest('id')->get();

        return $this->payload($deductions->toArray());
    }

    private function details(Request $request, bool $noteRequired = false): array
    {
        return $request->validate([
            'amount_cents' => ['required', 'integer', 'min:1', 'max:'.PayrollDeductionSettings::MAX_AMOUNT_CENTS],
            'note' => [Rule::requiredIf($noteRequired), 'nullable', 'string', 'max:500'],
        ]);
    }

    private function attributes(Request $request, PayPeriod $period, array $details): array
    {
        return [
            ...$details,
            'period_start' => $period->start->toDateString(),
            'period_end' => $period->end->toDateString(),
            'recorded_by' => $request->user()->getAuthIdentifier(),
            'payroll_scope' => PayrollScope::Crew->value,
        ];
    }

    private function period(Request $request, Tenant $tenant): PayPeriod
    {
        $dates = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $period = PayrollCalendar::for($tenant->company())->matching(Carbon::parse($dates['from']), Carbon::parse($dates['to']));
        abort_if($period === null, 422, 'Choose one company payroll cutoff.');

        return $period;
    }
}
