<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Hr\Models\Employee;
use App\Domain\Payroll\Models\CrewCutoffDeduction;
use App\Domain\Payroll\Models\PayRun;
use App\Domain\Shared\Enums\StoreCreditKind;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

final class CoopPayments
{
    public const KINDS = ['cash_advance', 'loan', 'crew_loan', 'mart_loan', 'mart'];

    public function report(string $companyId, array $filters, bool $canSeeNames): array
    {
        return DB::transaction(function () use ($companyId, $filters, $canSeeNames): array {
            $rows = $this->payments($companyId);
            if (isset($filters['month'])) {
                $start = CarbonImmutable::parse($filters['month'].'-01');
                $rows->whereBetween('payment_date', [$start->toDateString(), $start->endOfMonth()->toDateString()]);
            }
            if ($filters['interest_only'] ?? false) {
                $rows->where('interest_cents', '>', 0);
            }
            if (isset($filters['kind'])) {
                $rows->where('category', $filters['kind']);
            }

            // Sum across all pages. Approval freezes the deduction but does not pay the payroll.
            $groups = (clone $rows)->select('status')->groupBy('status')
                ->selectRaw('COUNT(*) AS entries, SUM(amount_cents) AS amount, SUM(interest_cents) AS interest')
                ->get()->keyBy('status');
            $totals = static function (string $status) use ($groups): array {
                $group = $groups->get($status);
                $amount = (int) ($group->amount ?? 0);
                $interest = (int) ($group->interest ?? 0);

                return [
                    'count' => (int) ($group->entries ?? 0),
                    'amount_cents' => $amount,
                    'interest_cents' => $interest,
                    'principal_cents' => $amount - $interest,
                ];
            };

            $status = $filters['status'] ?? PayRun::PAID;
            $size = (int) ($filters['per_page'] ?? 10);
            $page = (int) ($filters['page'] ?? 1);
            $entries = $rows->where('status', $status)->orderByDesc('payment_date')->orderByDesc('id')
                ->forPage($page, $size)->get();
            // The remaining amount is current, even when the selected month is in the past.
            $balances = CrewCutoffDeduction::query()->where('company_id', $companyId)
                ->whereKey($entries->pluck('deduction_id')->filter()->unique()->values())
                ->select(['id', 'amount_cents', 'converted_cents'])
                ->withSum(['payrollComponents as collected' => fn ($query) => $query
                    ->whereHas('line.payRun', fn ($run) => $run->where('status', PayRun::PAID))], 'amount_cents')
                ->get()->mapWithKeys(fn ($debt) => [$debt->id => max(0, $debt->amount_cents - $debt->converted_cents - (int) $debt->collected)]);
            $employees = $canSeeNames ? Employee::withTrashed()->where('company_id', $companyId)
                ->whereKey($entries->pluck('employee_id')->unique()->values())
                ->get(['id', 'first_name', 'last_name'])->keyBy('id') : collect();

            return [
                'paid' => $totals(PayRun::PAID),
                'approved' => $totals(PayRun::APPROVED),
                'can_see_names' => $canSeeNames,
                'entries' => $entries->map(static function (object $row) use ($employees, $canSeeNames, $balances): array {
                    $employee = $employees->get($row->employee_id);
                    $name = $employee ? trim($employee->first_name.' '.$employee->last_name) : null;

                    return [
                        'id' => $row->id,
                        'on' => $row->payment_date,
                        'employee' => $canSeeNames ? ($row->employee_name ?? $name) : null,
                        'reference' => $row->reference,
                        'category' => $row->category,
                        'installment' => $row->installment_number,
                        'term' => $row->loan_term,
                        'remaining_cents' => $balances->get($row->deduction_id),
                        'principal_cents' => (int) $row->amount_cents - (int) $row->interest_cents,
                        'interest_cents' => (int) $row->interest_cents,
                        'amount_cents' => (int) $row->amount_cents,
                    ];
                }),
            ];
        });
    }

    private function payments(string $companyId): Builder
    {
        // Use the actual component split. A partial installment can consist entirely of interest.
        $grammar = DB::connection()->getQueryGrammar();
        $interest = $grammar->wrap('c.loan_interest_cents');
        $debt = DB::table('pay_run_line_components as c')
            ->leftJoin('crew_cutoff_deductions as d', function (JoinClause $join): void {
                $join->on('d.id', '=', 'c.crew_cutoff_deduction_id')->on('d.company_id', '=', 'c.company_id');
            })
            ->where('c.company_id', $companyId)->where('c.kind', 'deduction')->where('c.amount_cents', '>', 0)
            ->where(fn ($q) => $q->whereIn('d.kind', ['loan', 'cash_advance'])
                // Older generated payslips predate the deduction link.
                ->orWhere(fn ($q) => $q->whereNull('c.crew_cutoff_deduction_id')->whereNull('c.pay_component_id')
                    ->where('c.added_by_hand', false)->where(fn ($q) => $q->where('c.name', 'Cash advance')
                        ->orWhere('c.name', 'like', 'Loan installment %')->orWhere('c.name', 'like', 'Mart loan installment %'))))
            ->select(['c.id', 'c.pay_run_line_id', 'c.amount_cents', 'd.installment_number', 'd.loan_term', 'd.id as deduction_id'])
            ->selectRaw("NULL AS manual_employee, NULL AS manual_date, COALESCE($interest, 0) AS interest_cents");

        $kind = $grammar->wrap('d.kind');
        $name = $grammar->wrap('c.name');
        $debt->selectRaw("CASE
            WHEN source_line_id IS NOT NULL THEN 'crew_loan'
            WHEN mart_loan_transition_id IS NOT NULL OR ($kind IS NULL AND $name LIKE 'Mart loan installment %') THEN 'mart_loan'
            WHEN $kind = 'cash_advance' OR ($kind IS NULL AND $name = 'Cash advance') THEN 'cash_advance'
            ELSE 'loan' END AS category");

        // A Mart payment already has one ledger row, including when payroll created it.
        // Conversions transfer debt and must never be counted as repayments.
        $mart = DB::table('store_credits')->where('company_id', $companyId)->whereNull('deleted_at')
            ->where('kind', StoreCreditKind::Payment->value)->where('amount_cents', '>', 0)
            ->select(['id', 'pay_run_line_id', 'amount_cents'])
            ->selectRaw("NULL AS installment_number, NULL AS loan_term, NULL AS deduction_id,
                employee_id AS manual_employee, charged_on AS manual_date, 0 AS interest_cents, 'mart' AS category");

        $date = $grammar->wrap('r.pay_date');
        $status = $grammar->wrap('r.status');
        $employee = $grammar->wrap('l.employee_id');
        $payments = DB::query()->fromSub($debt->unionAll($mart), 'p')
            ->leftJoin('pay_run_lines as l', fn (JoinClause $join) => $join->on('l.id', '=', 'p.pay_run_line_id')
                ->where('l.company_id', $companyId))
            ->leftJoin('pay_runs as r', fn (JoinClause $join) => $join->on('r.id', '=', 'l.pay_run_id')
                ->where('r.company_id', $companyId)->whereNull('r.deleted_at'))
            ->where(fn ($q) => $q->whereIn('r.status', [PayRun::PAID, PayRun::APPROVED])
                ->orWhere(fn ($q) => $q->whereNull('p.pay_run_line_id')->where('p.category', 'mart')))
            ->select(['p.*', 'l.name as employee_name', 'r.reference'])
            ->selectRaw("COALESCE($date, manual_date) AS payment_date, COALESCE($status, 'paid') AS status,
                COALESCE($employee, manual_employee) AS employee_id");

        return DB::query()->fromSub($payments, 'payments');
    }
}
