<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Finance\DTO\ExpenseCategoryData;
use App\Domain\Finance\DTO\ExpenseData;
use App\Domain\Finance\Models\Expense;
use App\Domain\Finance\Models\ExpenseCategory;
use App\Domain\Finance\Repositories\ExpenseRepository;
use App\Domain\Shared\Enums\PaySchedule;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Repositories\Repository;
use App\Domain\Shared\Services\CrudService;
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
            $expense = $this->expenses->create($this->withCreditCardTerms($data));

            if ($expense->recorded_by === null && $userId !== null) {
                $expense->forceFill(['recorded_by' => $userId])->save();
            }

            $this->syncCashFlowPayment($expense, $userId);

            return $this->attachToLedger($expense);
        }, 3);
    }

    public function updateExpense(Expense $expense, ExpenseData $data, ?int $actorId = null): Expense
    {
        return DB::transaction(function () use ($expense, $data, $actorId): Expense {
            $expense = Expense::query()->lockForUpdate()->findOrFail($expense->id);
            $previousAmount = $expense->amount_cents;
            $previousSource = $expense->cash_flow_payment_source;
            $expense = $this->expenses->update($expense, $this->withCreditCardTerms($data, $expense));
            $this->syncCashFlowPayment($expense, $actorId,
                $expense->amount_cents !== $previousAmount || $expense->cash_flow_payment_source !== $previousSource);

            return $this->attachToLedger($expense);
        }, 3);
    }

    private function withCreditCardTerms(ExpenseData $data, ?Expense $expense = null): ExpenseData
    {
        if (! ($data->is_credit_card_charge ?? $expense?->is_credit_card_charge)) {
            return $data;
        }

        $attributes = $data->persistable();
        if (! $expense?->is_credit_card_charge) {
            $attributes['status'] = ($data->status === StatusValue::Cancelled ? StatusValue::Cancelled : StatusValue::Pending)->value;
            $attributes['cash_flow_payment_source'] = null;
            $attributes['payment_source_id'] = null;
        } else {
            if ($expense->status !== StatusValue::Active && $data->status === StatusValue::Active) {
                throw ValidationException::withMessages(['status' => 'Settle this credit card charge in Payables.']);
            }

            unset($attributes['cash_flow_payment_source'], $attributes['payment_source_id']);
            if (($data->status ?? $expense->status) !== StatusValue::Active) {
                $attributes['cash_flow_payment_source'] = null;
            }
        }

        return ExpenseData::fromArray($attributes);
    }

    public function settle(Expense $expense, string $source, int $actorId): Expense
    {
        return DB::transaction(function () use ($expense, $source, $actorId): Expense {
            $expense = Expense::query()->lockForUpdate()->findOrFail($expense->id);
            abort_unless($expense->status === StatusValue::Pending, 409, 'Only a pending expense can be settled.');
            $expense->status = StatusValue::Active;
            $this->recordCashFlowPayment($expense, $source, $actorId);

            return $this->attachToLedger($expense);
        }, 3);
    }

    public function deleteExpense(Expense $expense, ?int $actorId): void
    {
        DB::transaction(function () use ($expense, $actorId): void {
            $expense = Expense::query()->lockForUpdate()->findOrFail($expense->id);
            $this->reverseCashFlowPayment($expense, $actorId);
            $this->delete($expense);
        }, 3);
    }

    private function syncCashFlowPayment(Expense $expense, ?int $actorId, bool $changed = false): void
    {
        $source = $expense->cash_flow_payment_source;
        $payable = $expense->status === StatusValue::Active && $source !== null && $expense->amount_cents > 0;
        if ($expense->cash_flow_payment_id !== null) {
            if ($payable && ! $changed && strtoupper($expense->currency) === 'PHP') {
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
        $this->funds->payFrom($expense->company_id, 'expense_payment', $id, $source, $expense->amount_cents, $actorId);
        $expense->forceFill(['cash_flow_payment_id' => $id, 'cash_flow_payment_source' => $source])->save();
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
