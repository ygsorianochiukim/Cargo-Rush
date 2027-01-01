<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Controllers;

use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\PayRun;
use App\Domain\Payroll\Models\PayRunLine;
use App\Domain\Payroll\Models\PayRunLineComponent;
use App\Domain\Payroll\Resources\PayRunResource;
use App\Domain\Payroll\Services\PayrollService;
use App\Domain\Payroll\Support\PayPeriod;
use App\Domain\Printing\Printables\CrewPayrollPrintable;
use App\Domain\Printing\Printables\PayrollRegisterPrintable;
use App\Domain\Printing\Printables\PayslipPrintable;
use App\Domain\Printing\Services\PrintRenderer;
use App\Domain\Shared\Enums\PayrollScope;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PayrollController extends ApiController
{
    public function __construct(private readonly PayrollService $payroll) {}

    public function index(Request $request): JsonResponse
    {
        $scope = $request->query('scope');

        $runs = $this->payroll->paginate([
            ...$this->filters($request),
            ...(in_array($scope, PayrollScope::values(), true) ? ['scope' => $scope] : []),
        ], $this->perPage($request));

        return $this->collection(PayRunResource::collection($runs), $runs);
    }

    public function show(PayRun $run): JsonResponse
    {
        return $this->item(new PayRunResource($this->payroll->find($run->getKey())));
    }

    public function pdf(Request $request, PayRun $run, PrintRenderer $renderer): Response
    {
        $lineId = $request->query('line');
        $run = $this->payroll->find($run->getKey());
        $data = (new PayRunResource($run))->resolve($request);

        if ($lineId === null && $run->isCrewRun()) {
            $role = $request->validate(['role' => ['sometimes', 'string', Rule::in(['all', 'driver', 'helper'])]])['role'] ?? 'all';
            $register = app(CrewPayrollPrintable::class);
            $sheet = $register->data([...$data, 'selected_role' => $role]);
            abort_if(empty($sheet['pages'][0]['tables']['register']['rows']), 422, 'No paid employees in this group.');

            return $renderer->download($register, $sheet, "payroll-{$data['reference']}-{$role}.pdf");
        }

        $line = $lineId === null ? null : collect($data['lines'])->firstWhere('id', $lineId);

        abort_if($lineId !== null && $line === null, 404, 'That person is not on this run.');

        if ($line === null) {
            $register = app(PayrollRegisterPrintable::class);

            return $renderer->download($register, $register->data($data), "payroll-{$data['reference']}.pdf");
        }

        $payslip = app(PayslipPrintable::class);

        return $renderer->download(
            $payslip,
            $payslip->data($data, [$line]),
            'payslip-'.$data['reference'].'-'.Str::slug($line['name']).'.pdf',
        );
    }

    public function periods(Request $request): JsonResponse
    {
        $calendar = $this->payroll->calendar();
        $scope = PayrollScope::tryFrom($request->string('scope')->toString()) ?? PayrollScope::Crew;

        $suggested = $calendar->justClosed();
        $month = $this->month($request) ?? $suggested->end;

        $periods = array_map(
            static function (PayPeriod $period) use ($calendar, $scope, $suggested): array {
                $fixed = $calendar->fixedPayDate($period, $scope);

                return [
                    ...$period->toArray(),
                    'suggested' => $period->matches($suggested),
                    'release' => ($fixed ?? $calendar->releaseFor($period->end))->toDateString(),
                    'fixed_pay_date' => $fixed !== null,
                ];
            },
            $calendar->inMonth((int) $month->year, (int) $month->month),
        );

        return $this->payload($periods, [
            'month' => $month->format('Y-m'),
            'calendar' => $calendar->toArray($month),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'scope' => ['sometimes', Rule::in(PayrollScope::values())],
            'period_start' => ['required', 'date'],
            'period_end' => ['required', 'date', 'after_or_equal:period_start'],
            'pay_date' => ['sometimes', 'date'],
        ]);

        $calendar = $this->payroll->calendar();

        $start = Carbon::parse($validated['period_start']);
        $period = $calendar->matching($start, Carbon::parse($validated['period_end']));

        if ($period === null) {
            throw ValidationException::withMessages([
                'period_start' => [$calendar->explainFor($start)],
            ]);
        }

        $scope = PayrollScope::from($validated['scope'] ?? PayrollScope::Office->value);
        $payDate = $calendar->fixedPayDate($period, $scope) ?? (isset($validated['pay_date'])
            ? Carbon::parse($validated['pay_date'])
            : $calendar->releaseFor($period->end));

        $run = $this->payroll->build(
            $period->start,
            $period->end,
            $payDate,
            $this->user($request),
            scope: $scope,
        );

        return $this->item(new PayRunResource($run), status: 201);
    }

    public function rebuild(Request $request, PayRun $run): JsonResponse
    {
        $rebuilt = $this->payroll->build(
            $run->period_start,
            $run->period_end,
            $run->pay_date,
            $this->user($request),
            $run,
        );

        return $this->item(new PayRunResource($rebuilt));
    }

    public function crewTripHistory(PayRunLine $line): JsonResponse
    {
        abort_unless($line->employee_id && $line->payRun?->isCrewRun(), 404);

        // Only the trips linked to this employee's payslip belong to that run.
        $slips = PayRunLine::query()->where('employee_id', $line->employee_id)
            ->whereHas('payRun', fn ($run) => $run->ofScope(PayrollScope::Crew))
            ->with([
                'payRun',
                'employee' => fn ($employees) => $employees->withTrashed()->select('id', 'driver_id'),
                'tripLinks.trip' => fn ($trips) => $trips->withTrashed()->select(
                    'id', 'reference', 'origin', 'destination', 'scheduled_at', 'driver_id', 'vehicle_id'),
                'tripLinks.trip.vehicle:id,plate',
                'tripLinks.trip.deliveryLog:id,trip_id,delivered_at',
            ])->get()->sortByDesc('payRun.period_end')->values();

        return $this->payload($slips->map(static function (PayRunLine $slip): array {
            $run = $slip->payRun;
            $recorded = $slip->tripLinks->pluck('salary_cents')->reject(fn ($value) => $value === null);

            return [
                'id' => $slip->id, 'reference' => $run->reference, 'period' => $run->periodLabel(),
                'status' => $run->status, 'basic_cents' => $slip->basic_cents,
                'pay_basis_label' => $slip->pay_basis?->label(),
                'recorded_cents' => $recorded->isEmpty() ? null : $recorded->sum(),
                'trips' => PayRunResource::tripDetails($slip),
            ];
        })->all())->header('Cache-Control', 'private, no-store');
    }

    public function loanRequests(): JsonResponse
    {
        $rows = PayRunLine::query()->whereHas('payRun', fn ($query) => $query->where('scope', 'crew'))
            ->whereIn('crew_loan->request_status', ['pending', 'configured'])
            ->with(['payRun', 'installments' => fn ($query) => $query->orderBy('installment_number')
                ->withSum(['payrollComponents as committed_cents' => fn ($q) => $q->committed()], 'amount_cents')])
            ->latest('updated_at')->get()
            ->map(fn (PayRunLine $line) => [
                'id' => $line->id, 'name' => $line->name, 'run_id' => $line->pay_run_id,
                'reference' => $line->payRun->reference, 'period' => $line->payRun->periodLabel(),
                'principal_cents' => $line->crew_loan['principal_cents'], 'mart_cents' => $line->crew_loan['mart_cents'],
                'mart_through' => $line->crew_loan['mart_through'],
                'status' => $line->installments->isNotEmpty() ? 'issued' : $line->crew_loan['request_status'],
                'total_cents' => $line->crew_loan['total_cents'],
                'installments' => $line->installments->map(fn ($row) => [
                    'end' => $row->period_end, 'amount_cents' => $row->amount_cents,
                    'remaining_cents' => max(0, $row->amount_cents - (int) $row->committed_cents),
                ]),
            ]);

        return response()->json(['data' => $rows]);
    }

    public function loanRequest(Request $request, PayRun $run, string $line): JsonResponse
    {
        $data = $request->validate([
            'term' => ['sometimes', 'integer', 'min:1'],
            'principal_cents' => ['required_with:term', 'integer', 'min:1'],
        ]);

        return $this->item(new PayRunResource($this->payroll->requestCrewTerms(
            $run, $line, isset($data['term']) ? (int) $data['term'] : null,
            isset($data['principal_cents']) ? (int) $data['principal_cents'] : null,
            $request->user(),
        )));
    }

    public function refreshStoreDeductions(PayRun $run): JsonResponse
    {
        return $this->item(new PayRunResource($this->payroll->refreshStoreDeductions($run)));
    }

    public function adjust(Request $request, PayRun $run, PayRunLine $line): JsonResponse
    {
        abort_unless($line->pay_run_id === $run->getKey(), 404, 'That payslip is not on this run.');

        $validated = $request->validate([
            'allowance_cents' => ['sometimes', 'integer', 'min:0'],
            'overtime_cents' => ['sometimes', 'integer', 'min:0'],
            'adjustments_cents' => ['sometimes', 'integer'],
            'adjustment_note' => ['nullable', 'string', 'max:255'],
            'sss_cents' => ['sometimes', 'integer', 'min:0'],
            'philhealth_cents' => ['sometimes', 'integer', 'min:0'],
            'pagibig_cents' => ['sometimes', 'integer', 'min:0'],
            'withholding_tax_cents' => ['sometimes', 'integer', 'min:0'],
            'withholding_tax_enabled' => ['sometimes', 'boolean'],
            'employer_sss_cents' => ['sometimes', 'integer', 'min:0'],
            'employer_ec_cents' => ['sometimes', 'integer', 'min:0'],
            'employer_philhealth_cents' => ['sometimes', 'integer', 'min:0'],
            'employer_pagibig_cents' => ['sometimes', 'integer', 'min:0'],
            'other_deductions_cents' => ['sometimes', 'integer', 'min:0'],
            'deduction_note' => ['nullable', 'string', 'max:255'],
            'deduction_plan' => ['sometimes', 'nullable', 'array:mart_cents,payments', 'required_array_keys:mart_cents,payments'],
            'deduction_plan.mart_cents' => ['integer', 'min:0'],
            'deduction_plan.payments' => ['array', 'list'],
            'deduction_plan.payments.*' => ['array:id,amount_cents', 'required_array_keys:id,amount_cents'],
            'deduction_plan.payments.*.id' => ['ulid', 'distinct:strict'],
            'deduction_plan.payments.*.amount_cents' => ['integer', 'min:0'],
        ]);

        $this->payroll->adjustLine($line, $validated);

        return $this->item(new PayRunResource($this->payroll->find($run->getKey())));
    }

    public function addDeduction(Request $request, PayRun $run, PayRunLine $line): JsonResponse
    {
        abort_unless($line->pay_run_id === $run->getKey(), 404, 'That payslip is not on this run.');

        $validated = $request->validate([
            'pay_component_id' => [
                'nullable', 'string',
                Rule::exists('pay_components', 'id')->where('company_id', app(Tenant::class)->id()),
            ],
            'name' => ['nullable', 'string', 'max:80'],
            'amount_cents' => ['required', 'integer', 'min:0'],
        ]);

        $this->payroll->addDeduction($line, $validated);

        return $this->item(new PayRunResource($this->payroll->find($run->getKey())), status: 201);
    }

    public function removeDeduction(PayRun $run, PayRunLine $line, PayRunLineComponent $component): JsonResponse
    {
        abort_unless($line->pay_run_id === $run->getKey(), 404, 'That payslip is not on this run.');
        abort_unless($component->pay_run_line_id === $line->getKey(), 404, 'That is not on this payslip.');

        $this->payroll->removeDeduction($component);

        return $this->item(new PayRunResource($this->payroll->find($run->getKey())));
    }

    public function approve(Request $request, PayRun $run): JsonResponse
    {
        $data = $request->validate(['expected_net_cents' => ['sometimes', 'integer', 'min:0']]);

        return $this->item(new PayRunResource(
            $this->payroll->approve($run, $this->user($request), $data['expected_net_cents'] ?? null),
        ));
    }

    public function pay(Request $request, PayRun $run): JsonResponse
    {
        $data = $request->validate(CashFlowFunds::paymentRules());

        return $this->item(new PayRunResource(
            $this->payroll->markPaid($run, $this->user($request), $data['funding_source'], $data['budget_subcategory']),
        ));
    }

    public function remittanceNumber(Request $request): JsonResponse
    {
        $on = $request->date('on') ?? now();

        return $this->payload(['remittance_no' => PayRun::nextRemittanceNo((int) $on->format('Y'))]);
    }

    public function remit(Request $request, PayRun $run): JsonResponse
    {
        $data = $request->validate([
            'remitted_on' => ['required', 'date', 'before_or_equal:today'],
            'reference' => ['nullable', 'string', 'max:120'],
            ...CashFlowFunds::paymentRules(),
        ], [
            'remitted_on.before_or_equal' => 'A remittance cannot be dated in the future.',
        ]);

        return $this->item(new PayRunResource($this->payroll->remit(
            $run,
            Carbon::parse($data['remitted_on'])->toDateString(),
            isset($data['reference']) ? trim((string) $data['reference']) ?: null : null,
            $this->user($request),
            $data['funding_source'], $data['budget_subcategory'],
        )));
    }

    public function destroy(PayRun $run): JsonResponse
    {
        $this->payroll->delete($run);

        return $this->noContent();
    }

    private function user(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User ? $user : null;
    }

    private function month(Request $request): ?Carbon
    {
        $value = trim((string) $request->query('month', ''));

        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->startOfMonth();
        } catch (\Throwable) {
            return null;
        }
    }
}
