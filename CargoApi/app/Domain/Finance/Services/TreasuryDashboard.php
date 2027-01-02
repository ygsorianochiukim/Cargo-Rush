<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Tenancy\Models\Company;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

class TreasuryDashboard
{
    private const ALLOCATIONS = ['budget_approval', 'budget_approval_reversal', 'transfer', 'transfer_reversal'];

    public function summary(string $companyId): array
    {
        return DB::transaction(function () use ($companyId): array {
            $balances = DB::table('company_cash_flow_accounts')->where('company_id', $companyId)->first();
            $categories = BudgetCategories::for(Company::query()->findOrFail($companyId));
            $categories['coop'] = [CashFlowFunds::COOP_CATEGORY];
            $activity = $this->activity($companyId);
            $accounts = [];

            foreach (CashFlowFunds::ACCOUNTS as $source => $field) {
                $balance = (int) ($balances->{$field} ?? 0);
                $names = array_unique([...$categories[$source], ...array_keys($activity[$source] ?? [])]);
                $remaining = 0;
                $rows = [];
                foreach ($names as $name) {
                    $funded = $activity[$source][$name]['funded'] ?? 0;
                    $spent = $activity[$source][$name]['spent'] ?? 0;
                    $net = $funded - $spent;
                    $remaining += max(0, $net);
                    $rows[] = [
                        'name' => (string) $name,
                        'historical' => ! in_array((string) $name, $categories[$source], true),
                        'funded_cents' => $funded,
                        'spent_cents' => $spent,
                        'available_cents' => max(0, min($net, $balance)),
                        'over_budget_cents' => max(0, -$net),
                    ];
                }

                $accounts[] = [
                    'source' => $source,
                    'balance_cents' => $balance,
                    // Edits, refunds and uncategorized expenses can change the shared balance.
                    'unallocated_cents' => max(0, $balance - $remaining),
                    'shortfall_cents' => max(0, $remaining - $balance),
                    'categories' => $rows,
                ];
            }

            $total = array_sum(array_column($accounts, 'balance_cents'));

            return [
                'total_cents' => $total,
                'accounts' => $accounts,
                ...$this->statistics($companyId, $total),
            ];
        });
    }

    private function statistics(string $companyId, int $balance): array
    {
        $today = CarbonImmutable::today(BillingCutoff::TIMEZONE);
        $movements = DB::table('company_cash_flow_movements')->where('company_id', $companyId);
        // Manila has a fixed UTC offset. Group by local day without requiring MySQL time zone tables.
        $day = DB::getDriverName() === 'sqlite'
            ? "DATE(created_at, '+8 hours')"
            : 'DATE(DATE_ADD(created_at, INTERVAL 8 HOUR))';
        // A transfer between accounts sums to zero. Manual edits change the balance only.
        $net = '('.implode(' + ', CashFlowFunds::BALANCES).')';
        $daily = (clone $movements)
            ->where('created_at', '>=', $today->subDays(179)->utc())
            ->where('created_at', '<', $today->addDay()->utc())
            ->selectRaw("$day AS posted_on, COUNT(*) AS entries, SUM($net) AS net_cents")
            ->selectRaw("SUM(CASE WHEN kind <> 'balance_edit' AND $net > 0 THEN $net ELSE 0 END) AS inflow")
            ->selectRaw("SUM(CASE WHEN kind <> 'balance_edit' AND $net < 0 THEN -$net ELSE 0 END) AS outflow")
            ->groupByRaw($day)->get()->keyBy('posted_on');

        $history = [];
        $in = $out = $change = 0;
        $periods = [];
        // Walk backwards from the actual balances so opening balances and days without postings carry through.
        for ($i = 1; $i <= 180; $i++) {
            $date = $today->subDays($i - 1)->toDateString();
            $row = $daily->get($date);
            $credit = (int) ($row->inflow ?? 0);
            $debit = (int) ($row->outflow ?? 0);
            $netChange = (int) ($row->net_cents ?? 0);
            if ($i <= 90) {
                $history[] = [
                    'date' => $date,
                    'balance_cents' => $balance - $change,
                    'inflow_cents' => $credit,
                    'outflow_cents' => $debit,
                    'entries' => (int) ($row->entries ?? 0),
                ];
            }
            $change += $netChange;
            $in += $credit;
            $out += $debit;
            if (in_array($i, [7, 30, 90], true)) {
                $periods[$i] = ['days' => $i, 'inflow_cents' => $in, 'outflow_cents' => $out, 'change_cents' => $change];
            }
            if (in_array($i, [14, 60, 180], true)) {
                $days = intdiv($i, 2);
                $periods[$days]['previous_inflow_cents'] = $in - $periods[$days]['inflow_cents'];
                $periods[$days]['previous_outflow_cents'] = $out - $periods[$days]['outflow_cents'];
            }
        }

        $recent = $movements->orderByDesc('created_at')->orderByDesc('id')->limit(12)
            ->get(['id', 'kind', 'created_at', 'budget_subcategory', ...CashFlowFunds::BALANCES])
            ->map(static function (object $row): array {
                $changes = [];
                foreach (CashFlowFunds::ACCOUNTS as $key => $field) {
                    if ((int) $row->{$field} !== 0) {
                        $changes[$key] = (int) $row->{$field};
                    }
                }
                $net = array_sum($changes);
                if ($net === 0 && count($changes) === 2) {
                    asort($changes, SORT_NUMERIC); // Show the source before the destination.
                }

                return [
                    'id' => $row->id, 'kind' => $row->kind, 'category' => $row->budget_subcategory,
                    'posted_at' => CarbonImmutable::parse($row->created_at, 'UTC')->setTimezone(BillingCutoff::TIMEZONE)->toIso8601String(),
                    'net_cents' => $net, 'amount_cents' => $net === 0 ? max([0, ...$changes]) : abs($net),
                    'accounts' => array_keys($changes),
                ];
            });

        return ['history' => array_reverse($history), 'periods' => array_values($periods), 'recent' => $recent];
    }

    private function activity(string $companyId): array
    {
        // Earlier postings stored the category only on the original request.
        $grammar = DB::connection()->getQueryGrammar();
        $label = 'COALESCE('.implode(', ', array_map($grammar->wrap(...), [
            'm.budget_subcategory', 'budget.budget_subcategory', 'payout.budget_subcategory',
        ])).')';
        $movements = DB::table('company_cash_flow_movements as m')
            ->leftJoin('budget_requisitions as budget', function (JoinClause $join): void {
                $join->on('budget.company_id', '=', 'm.company_id')->on('budget.id', '=', 'm.reference')
                    ->whereIn('m.kind', self::ALLOCATIONS);
            })
            ->leftJoin('payroll_fund_requests as payout', function (JoinClause $join): void {
                $join->on('payout.company_id', '=', 'm.company_id')->on('payout.id', '=', 'm.reference')
                    ->whereIn('m.kind', ['cash_advance_payout', 'loan_payout']);
            })
            ->where('m.company_id', $companyId)
            ->whereRaw("$label IS NOT NULL")
            ->select('m.kind')->selectRaw("$label AS category")
            ->groupBy('m.kind')->groupByRaw($label);
        foreach (CashFlowFunds::ACCOUNTS as $field) {
            $movements->selectRaw('SUM('.$grammar->wrap("m.$field").") AS $field");
        }

        $activity = [];
        foreach ($movements->get() as $movement) {
            $allocation = in_array($movement->kind, self::ALLOCATIONS, true);
            // The transfer label belongs to the destination, never to Savings.
            $fields = $allocation ? CashFlowFunds::TRANSFER_DESTINATIONS : CashFlowFunds::ACCOUNTS;
            foreach ($fields as $source => $field) {
                $delta = (int) $movement->{$field};
                if ($delta === 0) {
                    continue;
                }
                // A COOP count corrects available funding, never the amount paid in advances.
                $funding = $allocation || ($source === 'coop' && $movement->kind === 'balance_edit');
                $key = $funding ? 'funded' : 'spent';
                $prior = $activity[$source][$movement->category][$key] ?? 0;
                $activity[$source][$movement->category][$key] = $prior + ($funding ? $delta : -$delta);
            }
        }

        return $activity;
    }
}
