<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Controllers;

use App\Domain\Hr\Models\Employee;
use App\Domain\Payroll\Models\CrewCutoffDeduction;
use App\Domain\Payroll\Support\PayPeriod;
use App\Domain\Payroll\Support\PayrollCalendar;
use App\Domain\Shared\Enums\CrewEmployment;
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
        $period = $this->period($request, $tenant);
        $deductions = CrewCutoffDeduction::query()
            ->with('employee:id,driver_id,first_name,last_name')
            ->whereBetween('period_end', [$period->start->toDateString(), $period->end->toDateString()])
            ->latest('id')->get();

        return $this->payload($deductions->toArray());
    }

    public function store(Request $request, Tenant $tenant, Employee $employee): JsonResponse
    {
        abort_unless($employee->driver?->employment === CrewEmployment::Company, 404);
        $period = $this->period($request, $tenant);
        $details = $request->validate([
            'kind' => ['required', Rule::in(CrewCutoffDeduction::KINDS)],
            'amount_cents' => ['required', 'integer', 'min:1', 'max:100000000'],
            'note' => ['required_if:kind,other', 'nullable', 'string', 'max:500'],
        ]);

        $deduction = CrewCutoffDeduction::create([
            ...$details,
            'employee_id' => $employee->id,
            'period_start' => $period->start->toDateString(),
            'period_end' => $period->end->toDateString(),
            'recorded_by' => $request->user()->getAuthIdentifier(),
        ]);

        return $this->payload($deduction->toArray())->setStatusCode(201);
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
