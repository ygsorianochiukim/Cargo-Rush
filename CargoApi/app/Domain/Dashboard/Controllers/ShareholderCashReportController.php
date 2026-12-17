<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Controllers;

use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Dashboard\Services\CashFlowBankAccount;
use App\Domain\Dashboard\Services\ShareholderResolutions;
use App\Domain\Finance\Models\BudgetRequisition;
use App\Domain\Identity\Models\Permission;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class ShareholderCashReportController extends ApiController
{
    private const MONTH_AMOUNTS = [
        'opening', 'customer_receipts', 'other_receipts', 'fuel_tolls', 'crew_pay', 'subcontractors',
        'repairs', 'overhead', 'equipment_purchases', 'asset_sales', 'contributions', 'new_loans',
        'principal_paid', 'dividends', 'book_cash', 'invoices_issued', 'customer_unpaid',
        'customer_overdue', 'supplier_unpaid', 'supplier_overdue',
    ];

    private const WEEK_AMOUNTS = [
        'customer_receipts', 'other_receipts', 'fuel_tolls_crew', 'subcontractors', 'other_payments', 'principal_equipment',
    ];

    public function show(Request $request, Tenant $tenant, CashFlowBankAccount $accounts): JsonResponse
    {
        $company = $tenant->company();
        abort_if($company === null, 403);

        $company->refresh();

        $disbursements = BudgetRequisition::query()->whereNotNull('disbursed_on')
            ->select('disbursed_on', 'funding_source')->selectRaw('SUM(amount_cents) AS total_cents')
            ->groupBy('disbursed_on', 'funding_source')->orderBy('disbursed_on')->get()
            ->map(static fn (BudgetRequisition $row): array => [
                'on' => $row->disbursed_on->toDateString(),
                'source' => $row->funding_source,
                'amount_cents' => (int) $row->total_cents,
            ])->all();

        return $this->payload([
            'report' => $company->shareholder_cash_report,
            'cash_flow_account' => $accounts->linked($company),
            'budget_disbursements' => $disbursements,
            'can_edit_cash_flow_account' => $request->user()->hasPermission(Permission::CASH_FLOW_ACCOUNT_LINK),
        ]);
    }

    public function update(Request $request, Tenant $tenant, ShareholderResolutions $resolutions): JsonResponse
    {
        $companyId = $tenant->company()?->getKey();
        abort_if($companyId === null, 403);

        $today = now(BillingCutoff::TIMEZONE);
        $amount = ['required', 'integer', 'min:0', 'max:10000000000000'];
        $balance = ['required', 'integer', 'min:-10000000000000', 'max:10000000000000'];
        $rules = [
            'version' => ['required', 'integer', 'min:0'],
            'reserve' => $amount,
            'delayed_receipt' => $amount,
            'first_week_ending' => ['required', 'date_format:Y-m-d'],
            'months' => ['required', 'array', 'list', 'size:2'],
            'months.*' => ['required', 'array:month,'.implode(',', self::MONTH_AMOUNTS)],
            'months.*.month' => ['required', 'date_format:Y-m'],
            'weeks' => ['required', 'array', 'list', 'size:4'],
            'weeks.*' => ['required', 'array:'.implode(',', self::WEEK_AMOUNTS)],
        ];
        foreach (self::MONTH_AMOUNTS as $field) {
            $rules['months.*.'.$field] = in_array($field, ['opening', 'book_cash'], true) ? $balance : $amount;
        }
        foreach (self::WEEK_AMOUNTS as $field) {
            $rules['weeks.*.'.$field] = $amount;
        }
        $data = Validator::make($request->all(), $rules)->validate();

        $prior = Carbon::createFromFormat('!Y-m', $data['months'][0]['month'], $today->getTimezone());
        $current = Carbon::createFromFormat('!Y-m', $data['months'][1]['month'], $today->getTimezone());
        if ($current->format('Y-m') >= $today->format('Y-m') || ! $prior->addMonth()->equalTo($current)) {
            throw ValidationException::withMessages(['months' => 'Enter two consecutive completed months, oldest first.']);
        }
        if ($data['first_week_ending'] <= $current->endOfMonth()->toDateString()) {
            throw ValidationException::withMessages(['first_week_ending' => 'The forecast must start after the latest month-end.']);
        }
        if ($data['delayed_receipt'] > $data['weeks'][0]['customer_receipts']) {
            throw ValidationException::withMessages(['delayed_receipt' => 'The delayed amount cannot exceed expected Week 1 customer payments.']);
        }
        foreach ($data['months'] as $index => $month) {
            if ($month['customer_overdue'] > $month['customer_unpaid'] || $month['supplier_overdue'] > $month['supplier_unpaid']) {
                throw ValidationException::withMessages(["months.$index" => 'Overdue amounts cannot exceed the corresponding unpaid balance.']);
            }
        }

        return DB::transaction(function () use ($companyId, $data, $request, $resolutions): JsonResponse {
            $company = Company::query()->lockForUpdate()->findOrFail($companyId);
            $version = $company->shareholder_cash_report['version'] ?? 0;
            abort_unless($version === (int) $data['version'], 409, 'The cash report has changed. Refresh Cash Flow before editing.');

            $report = [
                'version' => $version + 1,
                'published_at' => now()->toIso8601String(),
                'reserve' => (int) $data['reserve'],
                'delayed_receipt' => (int) $data['delayed_receipt'],
                'first_week_ending' => $data['first_week_ending'],
                'months' => array_map(static fn (array $month): array => [
                    'month' => $month['month'],
                    ...array_map(intval(...), array_intersect_key($month, array_flip(self::MONTH_AMOUNTS))),
                ], $data['months']),
                'weeks' => array_map(static fn (array $week): array => array_map(intval(...), $week), $data['weeks']),
            ];
            $prior = $company->shareholder_cash_report ?? [];
            $company->forceFill(['shareholder_cash_report' => $report])->save();
            $fields = array_diff_key($report, array_flip(['version', 'published_at']));
            if ($fields != array_intersect_key($prior, $fields)) {
                $resolutions->publish($request->user(), 'cash_report', 'Cash Flow report updated');
            }

            return $this->payload($report);
        }, 3);
    }
}
