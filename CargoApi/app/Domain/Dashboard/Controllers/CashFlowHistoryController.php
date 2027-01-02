<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Controllers;

use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Finance\Models\BudgetRequisition;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trip\Services\TripAllowanceCashFlow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CashFlowHistoryController extends ApiController
{
    private const TYPES = [
        'billing' => ['billing_receipt', 'billing_receipt_reversal'],
        'budget' => ['budget_approval', 'budget_approval_reversal', 'budget_disbursement', 'budget_paid'],
        'payables' => ['cash_advance_payout', 'loan_payout', 'owner_payout', 'trucker_payout', 'supplier_payment', 'supplier_payment_reversal',
            'expense_payment', 'expense_payment_reversal', 'payroll_payment', 'thirteenth_month_pay', 'payroll_remittance', TripAllowanceCashFlow::KIND],
        'transfer' => ['transfer', 'transfer_reversal'],
        'refund' => ['savings_refund'],
        'manual' => ['balance_edit'],
    ];

    public function __invoke(Request $request, Tenant $tenant): JsonResponse
    {
        $company = $tenant->company();
        abort_if($company === null, 403);
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'type' => ['sometimes', Rule::in(array_keys(self::TYPES))],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
        ]);

        $rows = DB::table('company_cash_flow_movements as movement')
            ->leftJoin('budget_requisitions as requisition', function (JoinClause $join): void {
                $join->on('requisition.id', '=', 'movement.reference')
                    ->on('requisition.company_id', '=', 'movement.company_id')
                    ->where('requisition.status', BudgetRequisition::APPROVED)
                    ->whereIn('movement.kind', [...self::TYPES['budget'], ...self::TYPES['transfer']]);
            })
            ->leftJoin('payroll_fund_requests as payout', function (JoinClause $join): void {
                $join->on('payout.id', '=', 'movement.reference')
                    ->on('payout.company_id', '=', 'movement.company_id')
                    ->whereIn('movement.kind', ['cash_advance_payout', 'loan_payout']);
            })
            ->leftJoin('users as approver', function (JoinClause $join): void {
                $join->on('approver.id', '=', 'requisition.decided_by')
                    ->on('approver.company_id', '=', 'requisition.company_id');
            })
            ->leftJoin('users as payout_approver', function (JoinClause $join): void {
                $join->on('payout_approver.id', '=', 'payout.decided_by')
                    ->on('payout_approver.company_id', '=', 'payout.company_id');
            })
            ->leftJoin('users as recorder', function (JoinClause $join): void {
                $join->on('recorder.id', '=', 'movement.recorded_by')
                    ->on('recorder.company_id', '=', 'movement.company_id');
            })
            ->where('movement.company_id', $company->id);
        if (isset($filters['type'])) {
            $rows->whereIn('movement.kind', self::TYPES[$filters['type']]);
        }
        if (isset($filters['from'])) {
            $rows->where('movement.created_at', '>=', CarbonImmutable::parse($filters['from'], BillingCutoff::TIMEZONE)->utc());
        }
        if (isset($filters['to'])) {
            $rows->where('movement.created_at', '<', CarbonImmutable::parse($filters['to'], BillingCutoff::TIMEZONE)->addDay()->utc());
        }
        $page = $rows->orderByDesc('movement.created_at')->orderByDesc('movement.id')
            ->paginate(25, ['movement.*', 'approver.name as approver_name', 'recorder.name as recorder_name',
                'requisition.budget_subcategory as request_category', 'payout.budget_subcategory as payout_category',
                'payout.funding_source as payout_source', 'payout_approver.name as payout_approver_name']);

        return $this->payload([
            'entries' => $page->getCollection()->map(static fn (object $row): array => [
                'id' => $row->id,
                'kind' => $row->kind,
                'budget_subcategory' => $row->budget_subcategory ?? $row->request_category ?? $row->payout_category,
                'funding_source' => $row->payout_source ?? (in_array($row->kind, self::TYPES['payables'], true)
                    ? collect(CashFlowFunds::ACCOUNTS)->search(fn (string $field): bool => (int) $row->{$field} !== 0) ?: null
                    : null),
                'approver_name' => $row->approver_name ?? $row->payout_approver_name,
                'recorder_name' => $row->recorder_name,
                'recorded_at' => CarbonImmutable::parse($row->created_at, 'UTC')->toIso8601String(),
                'savings_change_cents' => (int) $row->savings_balance_cents,
                'coop_change_cents' => (int) $row->coop_balance_cents,
                'checking_change_cents' => (int) $row->checking_balance_cents,
                'cash_on_hand_change_cents' => (int) $row->cash_on_hand_cents,
                'company_fund_after_cents' => $row->company_fund_after_cents === null ? null : (int) $row->company_fund_after_cents,
                'settled_amount_cents' => $row->settled_amount_cents === null ? null : (int) $row->settled_amount_cents,
            ])->all(),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'total' => $page->total(),
        ])->header('Cache-Control', 'private, no-store');
    }
}
