<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Controllers;

use App\Domain\Hr\Models\Employee;
use App\Domain\Payroll\Models\CrewCutoffDeduction;
use App\Domain\Payroll\Models\MartLoanTransition;
use App\Domain\Payroll\Models\PayRunLineComponent;
use App\Domain\Payroll\Models\StoreCredit;
use App\Domain\Payroll\Requests\StoreCreditRequest;
use App\Domain\Payroll\Resources\StoreCreditResource;
use App\Domain\Payroll\Services\StoreCreditService;
use App\Domain\Payroll\Support\PayrollDeductionSettings;
use App\Domain\Shared\Http\Controllers\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StoreCreditController extends ApiController
{
    public function __construct(private readonly StoreCreditService $store) {}

    public function employees(Request $request): JsonResponse
    {
        $request->validate(['search' => ['nullable', 'string', 'max:120']]);
        $employees = Employee::query()->orderBy('last_name')->orderBy('first_name')->orderBy('id');
        $terms = preg_split('/\s+/u', trim($request->string('search')->toString()), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($terms as $term) {
            $employees->whereAny(['first_name', 'last_name', 'employee_no'], 'like', '%'.$term.'%');
        }

        $page = $employees->paginate($this->perPage($request), ['id', 'employee_no', 'first_name', 'last_name']);
        $balances = $this->store->balances($page->pluck('id')->all());

        return $this->payload($page->map(fn (Employee $employee): array => [
            'id' => $employee->id,
            'employee_no' => $employee->employee_no,
            'full_name' => trim($employee->first_name.' '.$employee->last_name),
            'balance_cents' => $balances[$employee->id],
        ])->all(), [
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ]);
    }

    public function index(Employee $employee): JsonResponse
    {
        $rows = $this->store->ledgerFor($employee->getKey());

        return $this->collection(
            StoreCreditResource::collection($rows),
            $rows,
            meta: [
                'balance_cents' => $this->store->balanceFor($employee->getKey()),
                'mart_loan_term' => PayrollDeductionSettings::for($employee->company)['mart_loan_term'],
                'crew_loan_term' => $employee->driver_id ? PayrollDeductionSettings::for($employee->company)['crew_loan_term'] : null,
                'debt_transactions' => CrewCutoffDeduction::query()->where('employee_id', $employee->id)
                    ->whereIn('kind', ['loan', 'cash_advance'])
                    ->with('payrollComponents.line.payRun:id,reference,status,period_end')
                    ->latest('period_end')->latest('id')->limit(100)->get()->map($this->debtTransaction(...))->all(),
                'mart_loan_transitions' => MartLoanTransition::query()->where('employee_id', $employee->id)
                    ->with(['payRunLine.payRun:id,reference,period_end', 'recordedBy:id,name', 'installments'])
                    ->latest('id')->limit(100)->get()->map($this->transition(...))->all(),
            ],
        );
    }

    private function debtTransaction(CrewCutoffDeduction $row): array
    {
        $run = $row->payrollComponents->map(fn (PayRunLineComponent $component) => $component->line?->payRun)
            ->filter()->sortByDesc('period_end')->first();
        $collected = $row->payrollComponents->filter(fn (PayRunLineComponent $component): bool => $component->line?->issuedAtSetup()
            || in_array($component->line?->payRun?->status, ['approved', 'paid'], true))->sum('amount_cents');

        return [
            'id' => $row->id,
            'kind' => $row->kind,
            'amount_cents' => $row->amount_cents,
            'period_end' => $row->period_end,
            'note' => $row->note,
            'loan_interest_cents' => $row->loan_interest_cents,
            'payroll_status' => $run?->status,
            'payroll_reference' => $run?->reference,
            'collected_cents' => (int) $collected,
            'converted_cents' => $row->converted_cents,
        ];
    }

    private function transition(MartLoanTransition $row): array
    {
        $run = $row->payRunLine->payRun;

        return [
            'id' => $row->id,
            'created_at' => $row->created_at->toISOString(),
            'recorded_by' => $row->recordedBy?->name,
            'source_reference' => $run->reference,
            'cutoff_end' => $run->period_end->toDateString(),
            'principal_cents' => $row->principal_cents,
            'combined_principal_cents' => $row->payRunLine->crew_loan['principal_cents'] ?? null,
            'deduction_limit_cents' => $row->deduction_limit_cents,
            'scheduled_debt_cents' => $row->scheduled_debt_cents,
            'loan_term' => $row->loan_term,
            'loan_rate_bp' => $row->loan_rate_bp,
            'first_cutoff_end' => $row->installments->first()?->period_end,
            'total_repayment_cents' => (int) $row->installments->sum('amount_cents'),
        ];
    }

    public function store(StoreCreditRequest $request, Employee $employee): JsonResponse
    {
        return $this->item(
            new StoreCreditResource(
                $this->store->record($employee, $request->validated(), $request->user()?->id),
            ),
            status: 201,
        );
    }

    public function destroy(StoreCredit $storeCredit): JsonResponse
    {
        $this->store->forget($storeCredit);

        return $this->noContent();
    }
}
