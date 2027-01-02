<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Accounting\Models\PaymentSource;
use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Finance\DTO\ExpenseCategoryData;
use App\Domain\Finance\DTO\ExpenseData;
use App\Domain\Finance\Models\Expense;
use App\Domain\Finance\Models\ExpenseCategory;
use App\Domain\Finance\Repositories\ExpenseRepository;
use App\Domain\Shared\Enums\PaymentSourceKind;
use App\Domain\Shared\Enums\PaySchedule;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Repositories\Repository;
use App\Domain\Shared\Services\CrudService;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\RateBook;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ExpenseService extends CrudService
{
    public function __construct(
        private readonly ExpenseRepository $expenses,
        private readonly FinanceService $finance,
        private readonly RateBook $rates,
        private readonly CashFlowFunds $funds,
    ) {}

    protected function repository(): Repository
    {
        return $this->expenses;
    }

    public function record(ExpenseData $data, ?int $userId): Expense
    {
        return DB::transaction(function () use ($data, $userId): Expense {
            /** @var Expense $expense */
            $expense = $this->expenses->create($this->withPaymentTerms($data));
            if ($expense->recorded_by === null && $userId !== null) {
                $expense->forceFill(['recorded_by' => $userId])->save();
            }

            $this->syncCashFlowPayment($expense, $userId, categoryChanged: true);

            return $this->attachToLedger($expense);
        }, 3);
    }

    public function updateExpense(Expense $expense, ExpenseData $data, ?int $actorId = null): Expense
    {
        return DB::transaction(function () use ($expense, $data, $actorId): Expense {
            $expense = Expense::query()->lockForUpdate()->findOrFail($expense->id);
            $previousStatus = $expense->status;
            $previousAmount = $expense->amount_cents;
            $previousSource = $expense->cash_flow_payment_source;
            $previousCategory = $expense->budget_subcategory;
            $expense = $this->expenses->update($expense, $this->withPaymentTerms($data, $expense));
            // Metadata edits on legacy records must not create a new debit.
            if ($expense->status === StatusValue::Active && $expense->amount_cents > 0
                && $expense->cash_flow_payment_source === null && $expense->payment_source_id === null
                && strtoupper($expense->currency) === 'PHP'
                && ($previousSource !== null || $previousStatus !== StatusValue::Active || $previousAmount !== $expense->amount_cents)) {
                throw ValidationException::withMessages(['cash_flow_payment_source' => 'Choose how this expense was paid.']);
            }
            $this->syncCashFlowPayment($expense, $actorId,
                $expense->amount_cents !== $previousAmount || $expense->cash_flow_payment_source !== $previousSource,
                $previousCategory !== $expense->budget_subcategory || $previousSource !== $expense->cash_flow_payment_source);

            return $this->attachToLedger($expense);
        }, 3);
    }

    private function withPaymentTerms(ExpenseData $data, ?Expense $expense = null): ExpenseData
    {
        $attributes = $data->persistable();
        if (! ($data->is_credit_card_charge ?? $expense?->is_credit_card_charge)) {
            if ($expense?->is_credit_card_charge) {
                $attributes['payment_source_id'] = null;
            }
            $source = array_key_exists('cash_flow_payment_source', $attributes)
                ? $data->cash_flow_payment_source : $expense?->cash_flow_payment_source;
            if ($source !== $expense?->cash_flow_payment_source && ! array_key_exists('budget_subcategory', $attributes)) {
                $attributes['budget_subcategory'] = null;
            }

            return ExpenseData::fromArray($attributes);
        }

        // The card identifies the liability. The cash account is chosen only at settlement.
        if ($expense?->is_credit_card_charge && $expense->status !== StatusValue::Active && $data->status === StatusValue::Active) {
            throw ValidationException::withMessages(['status' => 'Settle this credit card charge in Payables.']);
        }
        $existingCard = $expense?->is_credit_card_charge ? $expense->payment_source_id : null;
        $card = array_key_exists('payment_source_id', $attributes) ? $data->payment_source_id : $existingCard;
        if (! $expense?->is_credit_card_charge || $card !== $existingCard) {
            $this->requireActiveCard($card);
        }
        unset($attributes['budget_subcategory']);
        if (! $expense?->is_credit_card_charge) {
            $attributes['status'] = ($data->status === StatusValue::Cancelled ? StatusValue::Cancelled : StatusValue::Pending)->value;
            $attributes['cash_flow_payment_source'] = null;
        } else {
            unset($attributes['cash_flow_payment_source']);
            if (($data->status ?? $expense->status) !== StatusValue::Active) {
                $attributes['cash_flow_payment_source'] = null;
            }
        }

        if (array_key_exists('cash_flow_payment_source', $attributes)) {
            $attributes['budget_subcategory'] = null;
        }

        return ExpenseData::fromArray($attributes);
    }

    private function requireActiveCard(?string $id): void
    {
        if ($id === null || ! PaymentSource::query()->active()->where('kind', PaymentSourceKind::CreditCard->value)
            ->whereKey($id)->lockForUpdate()->first()) {
            throw ValidationException::withMessages(['payment_source_id' => 'Choose an active credit card from Wallets & Cards.']);
        }
    }

    public function settle(Expense $expense, string $source, int $actorId, string $subcategory, ?string $cardId = null): Expense
    {
        return DB::transaction(function () use ($expense, $source, $actorId, $subcategory, $cardId): Expense {
            $expense = Expense::query()->lockForUpdate()->findOrFail($expense->id);
            abort_unless($expense->status === StatusValue::Pending, 409, 'Only a pending expense can be settled.');
            if ($expense->is_credit_card_charge && $expense->payment_source_id === null) {
                // Older charges had no card recorded. Assign one before debiting the account.
                $this->requireActiveCard($cardId);
                $expense->payment_source_id = $cardId;
            } elseif ($cardId !== null) {
                abort_unless($expense->is_credit_card_charge && $cardId === $expense->payment_source_id,
                    409, 'The credit card changed. Reopen the charge to confirm the card.');
            }
            $expense->budget_subcategory = $subcategory;
            $expense->status = StatusValue::Active;
            $this->recordCashFlowPayment($expense, $source, $actorId);

            return $this->attachToLedger($expense);
        }, 3);
    }

    public function deleteExpense(Expense $expense, ?int $actorId, ?string $version = null): void
    {
        DB::transaction(function () use ($expense, $actorId, $version): void {
            $expense = Expense::query()->lockForUpdate()->findOrFail($expense->id);
            abort_if($version !== null && $expense->archiveVersion() !== $version, 409,
                'This expense changed. Review its latest amount and payment before archiving.');
            $this->reverseCashFlowPayment($expense, $actorId);
            $this->delete($expense);
        }, 3);
    }

    private function checkSubcategory(Expense $expense, ?string $source): void
    {
        if ($expense->budget_subcategory === null) {
            if ($source !== null && $expense->status !== StatusValue::Cancelled) {
                throw ValidationException::withMessages(['budget_subcategory' => 'Choose a budget subcategory.']);
            }

            return;
        }
        if ($source === null) {
            throw ValidationException::withMessages(['budget_subcategory' => 'Choose a payment account first.']);
        }
        $company = Company::query()->lockForUpdate()->findOrFail($expense->company_id);
        BudgetCategories::check($company, $source, $expense->budget_subcategory);
    }

    private function syncCashFlowPayment(Expense $expense, ?int $actorId, bool $changed = false, bool $categoryChanged = false): void
    {
        $source = $expense->cash_flow_payment_source;
        $payable = $expense->status === StatusValue::Active && $source !== null && $expense->amount_cents > 0;
        // A new debit validates inside CashFlowFunds under the same lock as the balance.
        if ($categoryChanged && (! $payable || ($expense->cash_flow_payment_id !== null && ! $changed))) {
            $this->checkSubcategory($expense, $source);
        }
        if ($expense->cash_flow_payment_id !== null) {
            if ($payable && ! $changed && strtoupper($expense->currency) === 'PHP') {
                if ($categoryChanged) {
                    $this->tagPayment($expense);
                }

                return;
            }
            $this->reverseCashFlowPayment($expense, $actorId);
            $expense->cash_flow_payment_id = null;
        }

        if ($payable) {
            $this->recordCashFlowPayment($expense, $source, $actorId);
        } elseif ($expense->isDirty('cash_flow_payment_id')) {
            $expense->save();
        }
    }

    private function recordCashFlowPayment(Expense $expense, string $source, ?int $actorId): void
    {
        abort_unless(strtoupper($expense->currency) === 'PHP', 422, 'Cash Flow accounts can pay expenses in PHP.');
        $id = (string) Str::ulid();
        $this->funds->payFrom($expense->company_id, 'expense_payment', $id, $source, $expense->amount_cents, $actorId, $expense->budget_subcategory);
        $expense->forceFill(['cash_flow_payment_id' => $id, 'cash_flow_payment_source' => $source])->save();
    }

    private function tagPayment(Expense $expense): void
    {
        DB::table('company_cash_flow_movements')->where([
            'company_id' => $expense->company_id, 'kind' => 'expense_payment', 'reference' => $expense->cash_flow_payment_id,
        ])->update(['budget_subcategory' => $expense->budget_subcategory]);
    }

    private function reverseCashFlowPayment(Expense $expense, ?int $actorId): void
    {
        if ($expense->cash_flow_payment_id !== null) {
            $this->funds->reverse($expense->company_id, 'expense_payment', $expense->cash_flow_payment_id, $actorId);
        }
    }

    private function attachToLedger(Expense $expense): Expense
    {
        if ($expense->truck_id === null) {
            return $expense;
        }

        $row = $this->finance->openDailyRowForTruck(
            truckId: $expense->truck_id,
            date: $expense->date ?? Carbon::now(),
        );

        if ($expense->ledger_entry_id !== $row->id) {
            $expense->forceFill(['ledger_entry_id' => $row->id])->save();
        }

        return $expense->refresh();
    }

    /** @return Collection<int, ExpenseCategory> */
    public function categories(bool $activeOnly = false)
    {
        return $this->expenses->categories($activeOnly);
    }

    public function createCategory(ExpenseCategoryData $data): ExpenseCategory
    {
        $attributes = $data->persistable();

        if (empty($attributes['key'])) {
            $attributes['key'] = $this->uniqueKey(Str::slug((string) ($attributes['name'] ?? 'category')));
        }

        return ExpenseCategory::create($attributes)->refresh();
    }

    public function updateCategory(ExpenseCategory $category, ExpenseCategoryData $data): ExpenseCategory
    {
        $category->update($data->persistable());

        return $category->refresh();
    }

    public function deleteCategory(ExpenseCategory $category): bool
    {
        if ($category->expenses()->exists() || $category->scheduledExpenses()->exists()) {
            $category->update(['status' => StatusValue::Inactive->value]);

            return false;
        }

        $category->delete();

        return true;
    }

    private function uniqueKey(string $base): string
    {
        $base = $base === '' ? 'category' : $base;
        $key = $base;
        $suffix = 2;

        while ($this->expenses->findCategoryByKey($key) !== null) {
            $key = "$base-".$suffix++;
        }

        return $key;
    }

    /** @return array<string, mixed> */
    public function report(Carbon $from, Carbon $to): array
    {
        $rows = $this->expenses->totalsByCategory($from, $to);
        $spend = $this->expenses->between($from, $to);

        $total = (int) $spend->sum('amount_cents');
        $overhead = (int) $spend->whereNull('truck_id')->sum('amount_cents');
        $vatable = $spend->where('is_vatable', true);
        $rateBp = $this->rates->vatRateBp();

        return [
            'range' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'categories' => $rows,
            'total_cents' => $total,
            'overhead_cents' => $overhead,
            'attributed_cents' => $total - $overhead,
            'vatable_cents' => (int) $vatable->sum('amount_cents'),
            'non_vatable_cents' => $total - (int) $vatable->sum('amount_cents'),
            'input_vat_cents' => (int) $vatable->sum(static fn (Expense $e): int => $e->vatCents($rateBp)),
            'vat_rate_bp' => $rateBp,
            'by_schedule' => array_map(static fn (PaySchedule $schedule): array => [
                'schedule' => $schedule->value,
                'label' => $schedule->label(),
                'amount_cents' => (int) $spend
                    ->filter(static fn (Expense $e): bool => ($e->pay_schedule ?? PaySchedule::OnReceipt) === $schedule)
                    ->sum('amount_cents'),
            ], PaySchedule::cases()),
            'entry_count' => $spend->count(),
            'currency' => 'PHP',
        ];
    }
}
