<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Services;

use App\Domain\Finance\Services\BudgetCategories;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CashFlowFunds
{
    public const BALANCES = ['cash_on_hand_cents', 'checking_balance_cents', 'savings_balance_cents', 'coop_balance_cents'];

    public const COOP_CATEGORY = 'Cash Advance';

    public const REFUND_SOURCES = [
        'checking' => 'checking_balance_cents',
        'cash_on_hand' => 'cash_on_hand_cents',
    ];

    public const TRANSFER_DESTINATIONS = [...self::REFUND_SOURCES, 'coop' => 'coop_balance_cents'];

    // COOP is reserved for approved cash advances, never a general payment option.
    public const PAYMENT_SOURCES = [...self::REFUND_SOURCES, 'savings' => 'savings_balance_cents'];

    public const ACCOUNTS = [...self::PAYMENT_SOURCES, 'coop' => 'coop_balance_cents'];

    public function __construct(private readonly ShareholderResolutions $resolutions) {}

    public static function paymentRules(): array
    {
        return [
            'funding_source' => ['required', Rule::in(array_keys(self::PAYMENT_SOURCES))],
            'budget_subcategory' => ['required', 'string', 'max:60'],
        ];
    }

    public function setCoopBalance(User $actor, int $amount, int $version): void
    {
        DB::transaction(function () use ($actor, $amount, $version): void {
            $id = $actor->company_id;
            Company::query()->lockForUpdate()->findOrFail($id);
            $account = DB::table('company_cash_flow_accounts')->where('company_id', $id)
                ->lockForUpdate()->first(['coop_balance_cents', 'fund_version']);
            abort_if($version !== (int) ($account?->fund_version ?? 0), 409,
                'The balances changed. Review the latest COOP amount before saving again.');

            $previous = (int) ($account?->coop_balance_cents ?? 0);
            if ($previous === $amount) {
                return;
            }

            // Record only the difference. The existing cash is already held by COOP.
            $this->post($id, 'balance_edit', (string) Str::ulid(), ['coop_balance_cents' => $amount - $previous],
                $actor->id, subcategory: self::COOP_CATEGORY);
            $this->resolutions->publish($actor, 'cash_account', 'COOP balance updated', [
                'previous_cents' => $previous, 'balance_cents' => $amount,
            ]);
        }, 3);
    }

    public function releaseAdvance(string $companyId, string $reference, int $amount, int $actorId): void
    {
        abort_unless($amount > 0, 422, 'Enter a positive cash advance amount.');
        $this->post($companyId, 'cash_advance_payout', $reference, ['coop_balance_cents' => -$amount],
            $actorId, $amount, subcategory: self::COOP_CATEGORY);
    }

    public function payFrom(
        string $companyId, string $kind, string $reference, ?string $source, int $amount, ?int $actorId,
        ?string $subcategory,
    ): void {
        if ($amount <= 0) {
            return;
        }
        if (! isset(self::PAYMENT_SOURCES[$source])) {
            throw ValidationException::withMessages(['funding_source' => 'Choose a payment account.']);
        }
        if ($subcategory === null) {
            throw ValidationException::withMessages(['budget_subcategory' => 'Choose a budget subcategory.']);
        }

        $this->post($companyId, $kind, $reference, [self::PAYMENT_SOURCES[$source] => -$amount],
            $actorId, $amount, subcategory: $subcategory, paymentSource: $source);
    }

    public function transfer(User $reviewer, string $reference, string $destination, int $amount, ?string $subcategory = null): void
    {
        if ($this->post($reviewer->company_id, 'transfer', $reference, [
            'savings_balance_cents' => -$amount,
            self::TRANSFER_DESTINATIONS[$destination] => $amount,
        ], $reviewer->id, subcategory: $subcategory)) {
            $this->resolutions->publish($reviewer, 'cash_account', 'Cash Flow funds transferred');
        }
    }

    public function refundToSavings(User $actor, string $reference, string $source, int $amount, int $version): void
    {
        DB::transaction(function () use ($actor, $reference, $source, $amount, $version): void {
            $posted = $this->post($actor->company_id, 'savings_refund', $reference, [
                self::REFUND_SOURCES[$source] => -$amount,
                'savings_balance_cents' => $amount,
            ], $actor->id, expectedVersion: $version);
            if ($posted) {
                $this->resolutions->publish($actor, 'cash_account', 'Unused funds returned to Savings', [
                    'reference' => $reference, 'source' => $source, 'amount_cents' => $amount,
                ]);
            }
        }, 3);
    }

    /**
     * @param  array<string, int>  $changes  Signed amounts in cents.
     */
    public function post(
        string $companyId, string $kind, string $reference, array $changes, ?int $actorId, ?int $settledAmount = null,
        ?int $expectedVersion = null, ?string $subcategory = null, ?string $paymentSource = null,
    ): bool {
        return DB::transaction(function () use ($companyId, $kind, $reference, $changes, $actorId, $settledAmount, $expectedVersion, $subcategory, $paymentSource): bool {
            $company = Company::query()->lockForUpdate()->findOrFail($companyId);
            $event = ['company_id' => $companyId, 'kind' => $kind, 'reference' => $reference];
            $existing = DB::table('company_cash_flow_movements')->where($event)->lockForUpdate()->first();
            $amounts = array_replace(array_fill_keys(self::BALANCES, 0), $changes);
            if ($existing !== null) {
                abort_unless($existing->budget_subcategory === $subcategory, 409, 'This movement already has a different subcategory.');
                foreach ($amounts as $field => $amount) {
                    abort_unless((int) $existing->{$field} === $amount, 409, 'This fund movement was already recorded with a different amount or destination.');
                }

                return false;
            }

            // Validate a new debit against the locked settings. Reversals keep the original label.
            if ($subcategory !== null && $paymentSource !== null) {
                BudgetCategories::check($company, $paymentSource, $subcategory);
            }

            $account = DB::table('company_cash_flow_accounts')->where('company_id', $companyId)->lockForUpdate()->first();
            abort_if($expectedVersion !== null && $expectedVersion !== (int) ($account?->fund_version ?? 0),
                409, 'Cash Flow changed. Refresh the page and check the balances before recording a refund.');
            $current = [];
            $balances = [];
            foreach ($amounts as $field => $amount) {
                $current[$field] = (int) ($account?->{$field} ?? 0) + $amount;
                if ($amount < 0 && $current[$field] < 0) {
                    $message = match ($field) {
                        'cash_on_hand_cents' => 'Insufficient cash on hand. Add funds or reduce the amount.',
                        'coop_balance_cents' => 'Insufficient COOP funds. Request a transfer from Savings before releasing this advance.',
                        'checking_balance_cents' => 'Insufficient funds in Checking. Add funds or reduce the amount.',
                        'savings_balance_cents' => match ($kind) {
                            'transfer', 'budget_approval', 'budget_disbursement' => 'Insufficient funds in Savings to release this budget.',
                            'billing_receipt_reversal' => null,
                            default => 'Insufficient funds in Savings. Add funds or reduce the amount.',
                        },
                    };
                    if ($message !== null) {
                        throw ValidationException::withMessages(['amount_cents' => $message]);
                    }
                }
                if ($amount !== 0) {
                    $balances[$field] = $current[$field];
                }
            }

            if ($balances !== []) {
                $balances['fund_version'] = ($account?->fund_version ?? 0) + 1;
                if ($account === null) {
                    DB::table('company_cash_flow_accounts')->insert(['company_id' => $companyId, ...$balances]);
                } else {
                    DB::table('company_cash_flow_accounts')->where('company_id', $companyId)->update($balances);
                }
            }

            $this->log([...$event, 'budget_subcategory' => $subcategory], $amounts, array_sum($current), $actorId, $settledAmount);

            return true;
        }, 3);
    }

    public function recordManualEntry(string $companyId, array $before, array $after, int $actorId): void
    {
        $amounts = [];
        $fundAfter = 0;
        foreach (self::BALANCES as $field) {
            $current = $after[$field] ?? 0;
            $amounts[$field] = $current - ($before[$field] ?? 0);
            $fundAfter += $current;
        }

        $this->log([
            'company_id' => $companyId,
            'kind' => 'balance_edit',
            'reference' => (string) Str::ulid(),
        ], $amounts, $fundAfter, $actorId);
    }

    private function log(array $event, array $amounts, int $fundAfter, ?int $actorId, ?int $settledAmount = null): void
    {
        DB::table('company_cash_flow_movements')->insert([
            ...$event, ...$amounts, 'recorded_by' => $actorId, 'created_at' => now(),
            'company_fund_after_cents' => $fundAfter, 'settled_amount_cents' => $settledAmount,
        ]);
    }

    public function reverse(string $companyId, string $kind, string $reference, ?int $actorId): void
    {
        DB::transaction(function () use ($companyId, $kind, $reference, $actorId): void {
            Company::query()->lockForUpdate()->findOrFail($companyId);
            $original = DB::table('company_cash_flow_movements')
                ->where(['company_id' => $companyId, 'kind' => $kind, 'reference' => $reference])->lockForUpdate()->first();
            if ($original !== null) {
                $changes = [];
                foreach (self::BALANCES as $field) {
                    $changes[$field] = -(int) $original->{$field};
                }
                $this->post($companyId, $kind.'_reversal', $reference, $changes, $actorId, subcategory: $original->budget_subcategory);
            }
        }, 3);
    }
}
