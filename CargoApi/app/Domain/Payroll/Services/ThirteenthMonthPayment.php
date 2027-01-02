<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Services;

use App\Domain\Accounting\DTO\JournalEntryData;
use App\Domain\Accounting\Models\Account;
use App\Domain\Accounting\Models\JournalEntry;
use App\Domain\Accounting\Services\JournalService;
use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\ThirteenthMonthEntry;
use App\Domain\Shared\Enums\JournalCategory;

class ThirteenthMonthPayment
{
    public function __construct(private CashFlowFunds $funds, private JournalService $journal) {}

    public function post(ThirteenthMonthEntry $entry, User $actor, array $row): void
    {
        $net = $entry->gross_cents - $entry->withheld_cents;
        $this->funds->payFrom($entry->company_id, 'thirteenth_month_pay', $entry->id,
            $entry->funding_source, $net, $actor->id, $entry->budget_subcategory);

        $codes = config('cargo.payroll.accounts');
        $cash = $entry->funding_source === 'cash_on_hand' ? 'cash_on_hand' : 'cash';
        $accounts = Account::query()->whereIn('code', array_values($codes))->pluck('id', 'code');
        // Follow the split between cost of services and office salaries in the annual payroll.
        $crew = $row['basic_cents'] > 0
            ? (int) round($entry->gross_cents * ($row['crew_basic_cents'] / $row['basic_cents']))
            : ($row['crew'] ? $entry->gross_cents : 0);
        if (! $accounts->has($codes['crew_wages_expense'])) {
            $crew = 0;
        }
        $lines = [];
        foreach ([
            ['salaries_expense', 'debit', $entry->gross_cents - $crew],
            ['crew_wages_expense', 'debit', $crew],
            [$cash, 'credit', $net],
            ['withholding_payable', 'credit', $entry->withheld_cents],
        ] as [$key, $side, $amount]) {
            if (! $amount) {
                continue;
            }
            $account = $accounts->get($codes[$key]);
            abort_unless($account, 422, "Payroll account {$codes[$key]} is missing from the chart.");
            $lines[] = ['account_id' => $account, 'side' => $side, 'amount_cents' => $amount];
        }

        $journal = $this->journal->create(JournalEntryData::fromArray([
            'entry_date' => now(ThirteenthMonthRegister::TIMEZONE)->toDateString(),
            'category' => JournalCategory::Payroll->value,
            'memo' => "13th month pay {$entry->year} / {$row['employee_no']}",
            'status' => JournalEntry::POSTED, 'source' => 'payroll',
            'source_type' => ThirteenthMonthEntry::class, 'source_id' => $entry->id,
            'lines' => $lines,
        ]), $actor);
        $entry->forceFill(['journal_entry_id' => $journal->id])->save();
    }
}
