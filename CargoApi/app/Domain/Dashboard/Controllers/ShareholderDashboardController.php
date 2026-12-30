<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Controllers;

use App\Domain\Accounting\Services\FinancialStatementService;
use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Dashboard\Services\CashFlowBankAccount;
use App\Domain\Dashboard\Services\ShareholderFinanceService;
use App\Domain\Dashboard\Services\ShareholderResolutions;
use App\Domain\Dashboard\Services\ShareRegisterService;
use App\Domain\Finance\Services\ReceivablesService;
use App\Domain\Identity\Models\Permission;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ShareholderDashboardController extends ApiController
{
    public function __construct(private readonly ShareRegisterService $shares) {}

    public function show(
        Request $request,
        FinancialStatementService $statements,
        ShareholderFinanceService $finance,
        ReceivablesService $receivables,
        CashFlowBankAccount $accounts,
        Tenant $tenant,
    ): JsonResponse {
        $company = $tenant->company();
        abort_if($company === null, 403);

        $today = now(BillingCutoff::TIMEZONE)->startOfDay();
        $selection = $request->validate([
            'cutoff' => ['sometimes', 'required', 'date_format:Y-m-d', 'before_or_equal:'.$today->toDateString(), 'prohibits:from,to'],
        ]);
        $cutoff = null;
        if (isset($selection['cutoff'])) {
            $cutoff = $this->cutoffRange(Carbon::parse($selection['cutoff'], $today->getTimezone()), $today);
            $from = Carbon::parse($cutoff['from'], $today->getTimezone());
            $to = Carbon::parse($cutoff['to'], $today->getTimezone());
            $previous = $this->cutoffRange($from->copy()->subDay(), $today);
            $previousFrom = Carbon::parse($previous['from'], $today->getTimezone());
            $previousTo = Carbon::parse($previous['to'], $today->getTimezone());
        } else {
            [$from, $to, $previousFrom, $previousTo] = $this->periods($request, $today);
        }

        $income = $statements->incomeStatement($from, $to);
        $previous = $statements->incomeStatement($previousFrom, $previousTo);
        $balance = $statements->balanceSheet($to);
        $invoices = $receivables->pesoPeriodSummary($from, $to);
        $priorInvoices = $receivables->pesoPeriodSummary($previousFrom, $previousTo);

        $company->refresh();

        return $this->payload([
            'portal_url' => config('app.shareholder_url'),
            'today' => $today->toDateString(),
            'cutoff' => $cutoff,
            'recent_cutoffs' => $this->recentCutoffs($today),
            'income' => $income,
            'receivables_cents' => $invoices['outstanding_cents'],
            'invoices' => $invoices,
            'previous' => [
                'range' => $previous['range'],
                'revenue_cents' => $previous['revenue']['total_cents'],
                'expenses_cents' => $previous['expenses']['total_cents'],
                'gross_profit_cents' => $previous['gross_profit_cents'],
                'receivables_cents' => $priorInvoices['outstanding_cents'],
                'invoices' => $priorInvoices,
                'revenue' => $previous['revenue'],
                'expenses' => $previous['expenses'],
                'net_income_cents' => $previous['net_income_cents'],
            ],
            'balance_sheet' => $balance,
            'asset_register' => $finance->assetTotals(),
            'billing' => $finance->billingBetween($from, $to),
            'share_register' => $this->shares->register($company),
            'cash_flow_account' => $accounts->linked($company),
            'can_edit_cash_flow_account' => $request->user()->hasPermission(Permission::CASH_FLOW_ACCOUNT_LINK),
        ]);
    }

    public function showAssets(Request $request, ShareholderFinanceService $finance, Tenant $tenant): JsonResponse
    {
        abort_if($tenant->company() === null, 403);
        $input = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'sort' => ['sometimes', Rule::in(['newest', 'cost', 'name'])],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['sometimes', 'integer', Rule::in([5, 10, 15, 20, 50])],
        ]);

        return $this->payload($finance->assetRegister(
            $input['search'] ?? '', $input['sort'] ?? 'newest', (int) ($input['page'] ?? 1),
            (int) ($input['per_page'] ?? 20),
        ));
    }

    public function showQuarterlySummary(Request $request, FinancialStatementService $statements, ReceivablesService $receivables, Tenant $tenant): JsonResponse
    {
        abort_if($tenant->company() === null, 403);

        $today = now(BillingCutoff::TIMEZONE)->startOfDay();
        $currentYear = $today->year;
        $input = $request->validate(['year' => ['sometimes', 'required', 'integer', 'between:1900,'.$currentYear]]);
        $year = (int) ($input['year'] ?? $currentYear);
        $quarters = [];

        for ($from = $today->copy()->setDate($year, 1, 1); $from->year === $year && $from->lte($today); $from->addQuarter()) {
            $quarterEnd = $from->copy()->endOfQuarter()->startOfDay();
            $to = $quarterEnd->min($today);
            $income = $statements->incomeStatement($from, $to);
            $quarters[] = [
                'quarter' => $from->quarter,
                'range' => $income['range'],
                'in_progress' => $to->lt($quarterEnd),
                'revenue_cents' => $income['revenue']['total_cents'],
                'expenses_cents' => $income['expenses']['total_cents'],
                'receivables_cents' => $receivables->pesoOutstandingBetween($from, $to),
                'net_income_cents' => $income['net_income_cents'],
            ];
        }

        return $this->payload(['year' => $year, 'current_year' => $currentYear, 'quarters' => $quarters]);
    }

    /** @return array{from: string, to: string} */
    private function cutoffRange(Carbon $reference, Carbon $today): array
    {
        $cutoff = BillingCutoff::forDate($reference);

        return ['from' => $cutoff['start'], 'to' => min($cutoff['end'], $today->toDateString())];
    }

    /** @return list<array{from: string, to: string}> */
    private function recentCutoffs(Carbon $today): array
    {
        $reference = $today;
        $cutoffs = [];
        for ($index = 0; $index < 12; $index++) {
            $range = $this->cutoffRange($reference, $today);
            $cutoffs[] = $range;
            $reference = Carbon::parse($range['from'], $today->getTimezone())->subDay();
        }

        return $cutoffs;
    }

    public function showActivity(Request $request, ShareholderFinanceService $finance, Tenant $tenant): JsonResponse
    {
        abort_if($tenant->company() === null, 403);

        $asOf = now(BillingCutoff::TIMEZONE);
        $today = $asOf->copy()->startOfDay();
        [$from, $to] = $this->periods($request, $today);
        $filters = $request->validate([
            'type' => ['sometimes', Rule::in(['receivables', 'payables', 'expenses', 'payments'])],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['sometimes', 'integer', Rule::in([10, 25, 50])],
        ]);
        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['per_page'] ?? 25);

        return $this->payload([
            'today' => $today->toDateString(),
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'updated_at' => $asOf->toIso8601String(),
            ...$finance->records($filters['type'] ?? 'receivables', $asOf, $from, $to, $page, $perPage, $request->filled('from')),
        ]);
    }

    public function showStatistics(Request $request, ShareholderFinanceService $finance, Tenant $tenant): JsonResponse
    {
        abort_if($tenant->company() === null, 403);

        $asOf = now(BillingCutoff::TIMEZONE);
        $today = $asOf->copy()->startOfDay();
        [$from, $to] = $this->periods($request, $today);

        return $this->payload([
            'today' => $today->toDateString(),
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            ...$finance->statistics($asOf, $from, $to),
        ]);
    }

    /** @return array{Carbon, Carbon, Carbon, Carbon} */
    private function periods(Request $request, Carbon $today): array
    {
        $dates = $request->validate([
            'from' => ['required_with:to', 'date_format:Y-m-d'],
            'to' => ['required_with:from', 'date_format:Y-m-d', 'after_or_equal:from', 'before_or_equal:'.$today->toDateString()],
        ]);
        $from = isset($dates['from']) ? Carbon::parse($dates['from'], $today->getTimezone()) : $today->copy()->startOfMonth();
        $to = isset($dates['to']) ? Carbon::parse($dates['to'], $today->getTimezone()) : $today;
        $previousTo = $from->copy()->subDay();
        $previousFrom = $previousTo->copy()->subDays((int) $from->diffInDays($to));

        return [$from, $to, $previousFrom, $previousTo];
    }

    public function updateRegister(Request $request, Tenant $tenant, ShareholderResolutions $resolutions): JsonResponse
    {
        $companyId = $tenant->company()?->getKey();
        abort_if($companyId === null, 403);

        $data = $request->validate([
            'version' => ['required', 'integer', 'min:0'],
            'holdings' => ['present', 'array', 'list', 'max:200'],
            'holdings.*' => ['required', 'array:name,shares'],
            'holdings.*.name' => ['required', 'string', 'max:150'],
            'holdings.*.shares' => ['required', 'integer', 'min:1', 'max:1000000000000'],
        ]);

        return DB::transaction(function () use ($companyId, $data, $request, $resolutions): JsonResponse {
            $company = Company::query()->lockForUpdate()->findOrFail($companyId);
            $current = $this->shares->register($company);
            abort_unless($current['version'] === (int) $data['version'], 409, 'The share register has changed. Refresh the dashboard and try again.');

            $holdings = array_map(static fn (array $holding): array => [
                'name' => $holding['name'],
                'shares' => (int) $holding['shares'],
            ], $data['holdings']);

            $offer = $company->share_offer;
            $issued = $this->shares->total($holdings) + $this->shares->total($current['purchased_holdings']);
            abort_if($offer !== null && $issued > $offer['authorized_shares'], 422,
                'The register would exceed the authorized number of shares.');

            $company->forceFill(['share_register' => [
                'version' => $current['version'] + 1,
                'holdings' => $holdings,
                'updated_at' => now()->toIso8601String(),
            ]])->save();
            if ($holdings !== $current['holdings']) {
                $resolutions->publish($request->user(), 'register', 'Shareholder register updated');
            }

            return $this->payload($this->shares->register($company));
        }, 3);
    }
}
