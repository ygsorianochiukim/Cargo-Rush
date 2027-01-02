<?php

declare(strict_types=1);

namespace App\Domain\Finance\Controllers;

use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Finance\Models\BudgetRequisition;
use App\Domain\Finance\Services\CoopPayments;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\PayrollFundRequest;
use App\Domain\Payroll\Models\PayRun;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CoopController extends ApiController
{
    public function dashboard(Request $request, Tenant $tenant, CoopPayments $payments): JsonResponse
    {
        $companyId = $tenant->id();
        abort_if($companyId === null || $tenant->isNobody(), 403);
        $filters = $request->validate([
            'interest_only' => ['sometimes', 'boolean'],
            'month' => ['sometimes', 'date_format:Y-m'],
            'kind' => ['sometimes', Rule::in(CoopPayments::KINDS)],
            'status' => ['sometimes', Rule::in([PayRun::PAID, PayRun::APPROVED])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $canSeeNames = $request->user()->hasPermission(Permission::FUND_RELEASE)
            || $request->user()->hasPermission('payroll.view');

        return $this->payload($payments->report($companyId, $filters, $canSeeNames))
            ->header('Cache-Control', 'private, no-store');
    }

    public function setBalance(Request $request, Tenant $tenant, CashFlowFunds $funds): JsonResponse
    {
        $actor = $request->user();
        abort_if(! $tenant->check() || $tenant->isNobody() || $actor->company_id !== $tenant->id(), 403);
        $data = $request->validate([
            'balance_cents' => ['required', 'integer', 'min:0', 'max:10000000000000'],
            'fund_version' => ['required', 'integer', 'min:0'],
        ]);

        $funds->setCoopBalance($actor, (int) $data['balance_cents'], (int) $data['fund_version']);

        return $this->payload(['balance_cents' => (int) $data['balance_cents']]);
    }

    public function __invoke(Request $request, Tenant $tenant): JsonResponse
    {
        $companyId = $tenant->id();
        abort_if($companyId === null || $tenant->isNobody(), 403);
        $request->validate(['page' => ['sometimes', 'integer', 'min:1']]);
        $canSeeRecipients = $request->user()->hasPermission(Permission::FUND_RELEASE)
            || $request->user()->hasPermission('payroll.manage');

        $summary = DB::transaction(function () use ($companyId, $canSeeRecipients): array {
            $account = DB::table('company_cash_flow_accounts')->where('company_id', $companyId)
                ->first(['coop_balance_cents', 'fund_version']);
            $ledger = DB::table('company_cash_flow_movements')->where('company_id', $companyId)
                ->where('coop_balance_cents', '<>', 0);
            $page = $ledger->orderByDesc('id')->paginate(20, ['id', 'kind', 'reference', 'created_at', 'coop_balance_cents', 'recorded_by']);
            $records = $page->getCollection();
            $editors = User::query()->where('company_id', $companyId)
                ->whereKey($records->where('kind', 'balance_edit')->pluck('recorded_by'))->pluck('name', 'id');
            $transfers = BudgetRequisition::query()->whereKey($records->where('kind', 'transfer')->pluck('reference'))
                ->pluck('title', 'id');
            $advances = $canSeeRecipients
                ? PayrollFundRequest::query()->whereKey($records->where('kind', 'cash_advance_payout')->pluck('reference'))
                    ->with('employee:id,first_name,last_name')->get()->keyBy('id')
                : collect();

            return [
                'balance_cents' => (int) ($account?->coop_balance_cents ?? 0),
                'fund_version' => (int) ($account?->fund_version ?? 0),
                'pending_cents' => (int) BudgetRequisition::query()->where('transfer_destination', 'coop')
                    ->where('status', BudgetRequisition::PENDING)->sum('amount_cents'),
                'approved_cents' => (int) PayrollFundRequest::query()->where('kind', 'cash_advance')
                    ->where('status', 'approved')->sum('amount_cents'),
                'entries' => $records->map(static function (object $entry) use ($transfers, $advances, $editors): array {
                    $advance = $advances->get($entry->reference);
                    $employee = $advance?->employee;

                    return [
                        'id' => $entry->id,
                        'posted_at' => CarbonImmutable::parse($entry->created_at, 'UTC')->toIso8601String(),
                        'kind' => $entry->kind,
                        'amount_cents' => (int) $entry->coop_balance_cents,
                        'detail' => match ($entry->kind) {
                            'balance_edit' => $editors->get($entry->recorded_by),
                            'cash_advance_payout' => $employee ? trim($employee->first_name.' '.$employee->last_name) : null,
                            default => $transfers->get($entry->reference),
                        },
                        'reference' => $advance?->payment_reference,
                    ];
                }),
                'page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
            ];
        });

        return $this->payload($summary)->header('Cache-Control', 'private, no-store');
    }
}
