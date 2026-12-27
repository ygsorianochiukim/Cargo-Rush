<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Services;

use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CashFlowFunds
{
    public const BALANCES = ['cash_on_hand_cents', 'checking_balance_cents', 'savings_balance_cents'];

    public const TRANSFER_DESTINATIONS = [
        'checking' => 'checking_balance_cents',
        'cash_on_hand' => 'cash_on_hand_cents',
    ];

    public const PAYMENT_SOURCES = [...self::TRANSFER_DESTINATIONS, 'savings' => 'savings_balance_cents'];

    public function __construct(private readonly ShareholderResolutions $resolutions) {}

    public function payFrom(string $companyId, string $kind, string $reference, ?string $source, int $amount, ?int $actorId): void
    {
        if ($source !== null && $amount > 0) {
            $this->post($companyId, $kind, $reference, [self::PAYMENT_SOURCES[$source] => -$amount], $actorId, $amount);
        }
    }

    public function transfer(User $reviewer, string $reference, string $destination, int $amount): void
    {
        if ($this->post($reviewer->company_id, 'transfer', $reference, [
            'savings_balance_cents' => -$amount,
            self::TRANSFER_DESTINATIONS[$destination] => $amount,
        ], $reviewer->id)) {
            $this->resolutions->publish($reviewer, 'cash_account', 'Cash Flow funds transferred');
        }
    }

    public function refundToSavings(User $actor, string $reference, string $source, int $amount, int $version): void
    {
        DB::transaction(function () use ($actor, $reference, $source, $amount, $version): void {
            $posted = $this->post($actor->company_id, 'savings_refund', $reference, [
                self::TRANSFER_DESTINATIONS[$source] => -$amount,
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
        ?int $expectedVersion = null,
    ): bool {
        return DB::transaction(function () use ($companyId, $kind, $reference, $changes, $actorId, $settledAmount, $expectedVersion): bool {
            Company::query()->lockForUpdate()->findOrFail($companyId);
            $event = ['company_id' => $companyId, 'kind' => $kind, 'reference' => $reference];
            $existing = DB::table('company_cash_flow_movements')->where($event)->lockForUpdate()->first();
            $amounts = array_replace(array_fill_keys(self::BALANCES, 0), $changes);
            if ($existing !== null) {
                foreach ($amounts as $field => $amount) {
                    abort_unless((int) $existing->{$field} === $amount, 409, 'This fund movement was already recorded with a different amount or destination.');
                }

                return false;
            }

            $account = DB::table('company_cash_flow_accounts')->where('company_id', $companyId)->lockForUpdate()->first();
            abort_if($expectedVersion !== null && $expectedVersion !== (int) ($account?->fund_version ?? 0),
                409, 'Cash Flow changed. Refresh the page and check the balances before recording a refund.');
            if (in_array($kind, ['cash_advance_payout', 'loan_payout'], true)
                && ($account?->cash_on_hand_cents ?? 0) + $amounts['cash_on_hand_cents'] < 0) {
                throw ValidationException::withMessages(['amount_cents' => 'Insufficient cash on hand for this disbursement.']);
            }
            if ($kind === 'savings_refund') {
                foreach (self::TRANSFER_DESTINATIONS as $field) {
                    if ($amounts[$field] < 0 && ($account?->{$field} ?? 0) < -$amounts[$field]) {
                        throw ValidationException::withMessages(['amount_cents' => 'The refund exceeds the available source balance.']);
                    }
                }
            }
            if ($kind === 'transfer' && ($account?->savings_balance_cents ?? 0) + $amounts['savings_balance_cents'] < 0) {
                throw ValidationException::withMessages(['amount_cents' => 'The transfer exceeds available Savings.']);
            }

            $current = [];
            $balances = [];
            foreach ($amounts as $field => $amount) {
                $current[$field] = (int) ($account?->{$field} ?? 0) + $amount;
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

            $this->log($event, $amounts, array_sum($current), $actorId, $settledAmount);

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
                $this->post($companyId, $kind.'_reversal', $reference, $changes, $actorId);
            }
        }, 3);
    }
}
