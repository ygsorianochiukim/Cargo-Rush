<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Finance\Models\BudgetRequisition;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\PayrollFundRequest;

class FinanceQueue
{
    public function __construct(private readonly PayablesService $payables) {}

    public static function canSettle(User $user): bool
    {
        return ($user->roleRecord?->isActive() ?? true)
            && $user->hasPermission('finance.view')
            && ($user->hasPermission('truckers.manage') || $user->hasPermission('expenses.manage'));
    }

    /** @return list<array<string, mixed>> */
    public function outstanding(bool $forDiscord = false): array
    {
        $rows = [];
        $today = now(BillingCutoff::TIMEZONE)->toDateString();
        foreach ($this->payables->overview()['groups'] as $group) {
            foreach ($group['lines'] as $line) {
                // A later billing or release date must not bring an earlier cutoff back into Discord.
                if ($forDiscord && isset($line['period_start']) && $line['period_start'] < OwnerPayablesService::FIRST_PORTAL_CUTOFF) {
                    continue;
                }
                $amount = $line['amount_cents'] - $line['in_flight_cents'];
                if ($amount <= 0) {
                    continue;
                }
                $tab = match ($group['key']) {
                    'truck_owners' => $line['truck_scope'] === 'rented_share' ? 'rented'
                        : ($line['period_start'] < OwnerPayablesService::FIRST_PORTAL_CUTOFF ? 'statements' : 'subcontracted'),
                    'truckers' => 'wallets',
                    'payroll' => 'payroll',
                    default => ($line['is_credit_card_charge'] ?? false) ? 'cards'
                        : (($line['scheduled'] ?? false) ? 'scheduled' : ($group['key'] === 'rented_trucks' ? 'rented' : 'expenses')),
                };
                $rows[] = [
                    ...$line, 'tab' => $tab, 'amount_cents' => $amount,
                    'currency' => $line['currency'] ?? 'PHP',
                    'overdue' => $line['due_on'] !== null && $line['due_on'] < $today,
                ];
            }
        }

        return collect($rows)->sortBy(fn (array $row) => $row['due_on'] ?? '9999-12-31')->values()->all();
    }

    /** @return list<array<string, mixed>> */
    public function summary(?User $viewer = null, bool $forDiscord = false): array
    {
        return $this->actions($this->outstanding($forDiscord), $viewer);
    }

    public function discordQueue(): array
    {
        $items = $this->outstanding(forDiscord: true);

        return [
            'actions' => $this->actions($items, null),
            'truck_cards' => collect($items)->flatMap(self::truckCards(...))->values()->all(),
        ];
    }

    /** Each truck has a stable card. A changed bill invalidates every button for that owner cutoff. */
    public static function truckCards(array $item): array
    {
        $owner = $item['settle_at'] === OwnerPayablesService::SETTLE_AT;
        if ($item['currency'] !== 'PHP' || (! $owner && empty($item['rent_plate']))) {
            return [];
        }
        if (! $owner && $item['is_credit_card_charge'] && (! $item['credit_card_id'] || ! $item['credit_card_label'])) {
            return [];
        }
        $trucks = $owner ? $item['truck_breakdown'] : [
            ['vehicle_id' => 'rent', 'plate' => $item['rent_plate'], 'net_cents' => $item['amount_cents']],
        ];
        $version = substr(hash('sha256', json_encode($item, JSON_THROW_ON_ERROR)), 0, 24);
        $cards = [];
        foreach ($trucks as $truck) {
            if ($truck['net_cents'] <= 0) {
                continue;
            }
            $cards[] = [
                'key' => substr(hash('sha256', $item['id'].':'.$truck['vehicle_id']), 0, 32),
                'version' => $version,
                'kind' => $owner ? 'owner' : 'rent',
                'plate' => $truck['plate'] ?: 'Unplated truck',
                'owner' => $owner ? $item['name'] : $item['rent_payee'],
                'period' => $owner ? $item['period_label'] : $item['rent_month'],
                'due_on' => $item['due_on'],
                'overdue' => $item['overdue'],
                'truck_cents' => $truck['net_cents'],
                'payment_cents' => $item['amount_cents'],
                'truck_count' => count($trucks),
            ];
        }

        return $cards;
    }

    private function actions(array $items, ?User $viewer): array
    {
        $actions = [];
        if (! $viewer || $viewer->hasPermission(Permission::BUDGET_APPROVE)) {
            $pending = BudgetRequisition::query()->where('status', 'pending')->count();
            if (! $viewer || PayrollFundRequest::canReview($viewer)) {
                $pending += PayrollFundRequest::query()->where('status', 'pending')->count();
            }
            if ($pending) {
                $actions[] = ['label' => 'Awaiting approval', 'count' => $pending, 'path' => '/budget-approvals'];
            }
        }
        if (! $viewer || $viewer->hasPermission(Permission::FUND_RELEASE)) {
            $approved = PayrollFundRequest::query()->where('status', 'approved')->count();
            if ($approved) {
                $actions[] = ['label' => 'Approved for release', 'count' => $approved, 'path' => '/treasury/fund-releases'];
            }
        }

        $labels = ['rented' => 'Truck rent', 'subcontracted' => 'Owner payments', 'wallets' => 'Trucker wallets', 'statements' => 'Earlier owner balances',
            'expenses' => 'Expenses and suppliers', 'cards' => 'Credit cards', 'scheduled' => 'Scheduled bills', 'payroll' => 'Payroll'];
        foreach (collect($items)->groupBy(['tab', 'currency']) as $tab => $currencies) {
            foreach ($currencies as $currency => $items) {
                $actions[] = [
                    'label' => $labels[$tab], 'count' => $items->count(),
                    'path' => $tab === 'statements' ? '/owner-pay-report' : '/payables',
                    'tab' => $tab === 'statements' ? null : $tab,
                    'cutoff' => $tab === 'subcontracted' ? $items->first()['period_end'] : null,
                    'overdue' => $items->where('overdue', true)->count(),
                    'amount_cents' => $items->sum('amount_cents'), 'currency' => $currency,
                ];
            }
        }

        return $actions;
    }

    /** @return list<array<string, mixed>> */
    public function eligible(User $user): array
    {
        $expenses = $user->hasPermission('expenses.manage');
        $owners = $user->hasPermission('truckers.manage');

        return array_values(array_filter($this->outstanding(), static fn (array $item): bool => $item['currency'] === 'PHP' && (
            ($expenses && $item['settle_at'] === '/expenses'
                && (! $item['is_credit_card_charge'] || ($item['credit_card_id'] && $item['credit_card_label'])))
            || ($owners && $item['settle_at'] === OwnerPayablesService::SETTLE_AT
                && $item['period_start'] >= OwnerPayablesService::FIRST_PORTAL_CUTOFF)
        )));
    }
}
