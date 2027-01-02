<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Controllers;

use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\PayrollFundRequest;
use App\Domain\Payroll\Services\CashAdvanceDiscord;
use App\Domain\Payroll\Services\DriverPayService;
use App\Domain\Payroll\Services\PayrollService;
use App\Domain\Payroll\Support\PayrollCalendar;
use App\Domain\Payroll\Support\PayrollDeductionSettings;
use App\Domain\Shared\Enums\CrewEmployment;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

use function Illuminate\Support\defer;

class PayrollFundRequestController extends ApiController
{
    private function staff(User $user): void
    {
        abort_if(! $user->company_id || in_array($user->systemRole(), [Role::Customer, Role::Trucker, Role::TruckerDriver], true), 403);
    }

    public function mobile(Request $request): JsonResponse
    {
        $user = $request->user();
        $this->staff($user);
        $employees = DriverPayService::employeesFor($user);
        $mine = PayrollFundRequest::query()->where(function ($rows) use ($employees, $user): void {
            $rows->where(fn ($own) => $own->whereNull('employee_id')->where('requested_by', $user->id));
            if ($employees->count() === 1) {
                $rows->orWhere('employee_id', $employees->first()->id);
            }
        })->latest('id')->limit(100)->get();

        return $this->payload(['mine' => $mine->toArray(), 'pending' => PayrollFundRequest::pendingForReview($user)]);
    }

    public function requestAdvance(Request $request, Tenant $tenant, CashAdvanceDiscord $discord): JsonResponse
    {
        $this->staff($request->user());
        $employees = DriverPayService::employeesFor($request->user());

        $row = $this->create($request, $tenant, $employees->count() === 1 ? $employees->first() : null, 'cash_advance');
        defer(fn () => $tenant->use($row->company_id, fn () => $discord->notifyIfOffline($row->id)));

        return $this->payload($row->toArray())->setStatusCode(201);
    }

    public function approved(): JsonResponse
    {
        return $this->payload(PayrollFundRequest::query()->with(['employee:id,first_name,last_name', 'requester:id,name'])
            ->where('status', 'approved')->orderBy('decided_at')->orderBy('id')->get()->toArray());
    }

    public function office(Request $request): JsonResponse
    {
        $kind = $request->validate(['kind' => ['required', Rule::in(['cash_advance', 'loan'])]])['kind'];

        return $this->payload(PayrollFundRequest::query()->with(['employee:id,first_name,last_name', 'requester:id,name'])
            ->where('kind', $kind)->whereIn('status', ['pending', 'approved'])->oldest('id')->get()->toArray());
    }

    public function requestForEmployee(Request $request, Tenant $tenant, Employee $employee): JsonResponse
    {
        $kind = $request->validate(['kind' => ['required', Rule::in(['cash_advance', 'loan'])]])['kind'];

        return $this->payload($this->create($request, $tenant, $employee, $kind)->toArray())->setStatusCode(201);
    }

    private function create(Request $request, Tenant $tenant, ?Employee $employee, string $kind): PayrollFundRequest
    {
        if ($employee !== null) {
            $this->eligible($employee, $kind);
        }
        $settings = PayrollDeductionSettings::for($tenant->company());
        $details = $request->validate([
            'amount_cents' => ['required', 'integer', 'min:1', 'max:'.$settings[$kind.'_max_amount_cents']],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        if ($kind === 'loan') {
            $term = $request->validate(['loan_term' => ['required', 'integer', 'min:1', 'max:'.min($details['amount_cents'], $settings['loan_max_cutoffs'])]])['loan_term'];
            $details['loan_term'] = $term;
            $details['rate_bp'] = PayrollDeductionSettings::rateForTerm($settings, (int) $term);
            abort_if($request->has('expected_rate_bp') && $request->integer('expected_rate_bp') !== $details['rate_bp'], 409, 'The loan rate changed. Refresh the repayment preview.');
        }
        $row = PayrollFundRequest::create([...$details, 'kind' => $kind, 'employee_id' => $employee?->id, 'requested_by' => $request->user()->id]);

        return $row->refresh();
    }

    private function eligible(Employee $employee, string $kind): void
    {
        abort_unless(! $employee->trashed() && $employee->isActive(), 422, 'Choose an active payroll employee.');
        if ($kind === 'loan' || $employee->driver_id !== null) {
            abort_unless($employee->driver?->employment === CrewEmployment::Company, 422, 'This employee is outside company crew payroll.');
        }
    }

    public function decide(Request $request, PayrollFundRequest $fundRequest): JsonResponse
    {
        abort_unless(PayrollFundRequest::canReview($request->user()), 403);
        $status = $request->validate(['status' => ['required', Rule::in(['approved', 'declined'])]])['status'];
        $fundRequest->recordDecision($request->user(), $status);

        return $this->noContent();
    }

    public function disburse(Request $request, PayrollFundRequest $fundRequest, Tenant $tenant, PayrollService $payroll, CashFlowFunds $funds): JsonResponse
    {
        $input = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'payment_reference' => ['required', 'string', 'max:120'],
            ...($fundRequest->kind === 'cash_advance' ? [
                'funding_source' => ['sometimes', Rule::in(['coop'])],
                'budget_subcategory' => ['sometimes', Rule::in([CashFlowFunds::COOP_CATEGORY])],
            ] : CashFlowFunds::paymentRules()),
        ]);
        $period = PayrollCalendar::for($tenant->company())->matching(Carbon::parse($input['from']), Carbon::parse($input['to']));
        abort_if($period === null, 422, 'Choose a payroll cutoff.');
        DB::transaction(function () use ($request, $fundRequest, $payroll, $period, $funds, $input): void {
            $row = PayrollFundRequest::query()->lockForUpdate()->findOrFail($fundRequest->id);
            abort_unless($row->status === 'approved', 409, 'Only an approved, unpaid request can be disbursed.');
            $employee = $row->employee;
            if ($employee === null) {
                $employees = DriverPayService::employeesFor($row->requester);
                abort_unless($employees->count() === 1, 422, 'Link the requester to one payroll employee before disbursement.');
                $employee = $employees->first();
            }
            $this->eligible($employee, $row->kind);
            $actor = $request->user()->id;
            $data = ['kind' => $row->kind, 'amount_cents' => $row->amount_cents, 'note' => $row->note,
                'period_start' => $period->start->toDateString(), 'period_end' => $period->end->toDateString(), 'recorded_by' => $actor];
            $deduction = $row->kind === 'loan'
                ? $payroll->scheduleCrewLoan($employee, $period, $data, $row->loan_term, $row->rate_bp)
                : $payroll->recordCashAdvance($employee, $period, $data);
            if ($row->kind === 'cash_advance') {
                $input['funding_source'] = 'coop';
                $input['budget_subcategory'] = CashFlowFunds::COOP_CATEGORY;
                $funds->releaseAdvance($row->company_id, $row->id, $row->amount_cents, $actor);
            } else {
                $funds->payFrom($row->company_id, 'loan_payout', $row->id, $input['funding_source'], $row->amount_cents, $actor, $input['budget_subcategory']);
            }
            $row->forceFill(['status' => 'disbursed', 'discord_resolved_at' => null, 'employee_id' => $employee->id, 'disbursed_at' => now(), 'disbursed_by' => $actor,
                'funding_source' => $input['funding_source'], 'budget_subcategory' => $input['budget_subcategory'],
                'deduction_id' => $deduction->id, 'payment_reference' => $input['payment_reference']])->saveOrFail();
        }, 3);

        return $this->noContent();
    }
}
