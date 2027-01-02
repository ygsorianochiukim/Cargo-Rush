<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Services;

use App\Domain\Accounting\Models\PaymentSource;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\PaymentSourceKind;
use App\Domain\Tenancy\Models\Company;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CashFlowBankAccount
{
    public const ADDITIONAL_BALANCES = CashFlowFunds::BALANCES;

    private const BALANCES = ['remaining_balance_cents', ...self::ADDITIONAL_BALANCES];

    public function __construct(private readonly ShareholderResolutions $resolutions, private readonly CashFlowFunds $funds) {}

    public function linked(Company $company): ?array
    {
        $row = DB::table('company_cash_flow_accounts')->where('company_id', $company->id)->first();
        if ($row === null) {
            return null;
        }

        $source = $row->payment_source_id === null ? null : $this->eligible($company)->find($row->payment_source_id);

        return $this->recordedAccount($source, $this->balances($row), $row->balance_recorded_at, (int) $row->fund_version);
    }

    public function choices(Company $company): array
    {
        return $this->eligible($company)->orderBy('name')->get()->map($this->summary(...))->all();
    }

    public function recordBudgetWithdrawal(string $companyId, string $reference, int $amount, int $actorId): string
    {
        $company = Company::query()->lockForUpdate()->findOrFail($companyId);
        $account = DB::table('company_cash_flow_accounts')->where('company_id', $companyId)->lockForUpdate()->first();
        if ($account?->payment_source_id === null || $account->remaining_balance_cents === null
            || $this->eligible($company)->lockForUpdate()->find($account->payment_source_id) === null) {
            throw ValidationException::withMessages(['funding_source' => 'Link an active bank account with a recorded balance in Cash Flow first.']);
        }

        if ($this->funds->post($companyId, 'budget_disbursement', $reference, ['savings_balance_cents' => -$amount], $actorId)) {
            DB::table('company_cash_flow_accounts')->where('company_id', $companyId)->decrement('remaining_balance_cents', $amount);
        }

        return $account->payment_source_id;
    }

    public function link(
        Company $company, int $editorId, string $sourceId, int $balance, array $additionalBalances = [], ?int $expectedVersion = null,
    ): array {
        return DB::transaction(function () use ($company, $editorId, $sourceId, $balance, $additionalBalances, $expectedVersion): array {
            $company = Company::query()->lockForUpdate()->findOrFail($company->getKey());
            $editor = $this->editor($editorId);

            $source = $this->eligible($company)->lockForUpdate()->find($sourceId);
            if ($source === null) {
                throw ValidationException::withMessages(['payment_source_id' => 'Choose an active company bank account.']);
            }

            $recordedAt = now();
            $previous = DB::table('company_cash_flow_accounts')->where('company_id', $company->getKey())->lockForUpdate()->first();
            $version = (int) ($previous?->fund_version ?? 0);
            abort_if($expectedVersion !== null && $expectedVersion !== $version, 409, 'Cash Flow changed while you were editing. Refresh before saving.');
            $previousBalances = $this->balances($previous);
            $balances = [
                ...$previousBalances,
                ...array_map(static fn ($value): ?int => $value === null ? null : (int) $value, $additionalBalances),
                'remaining_balance_cents' => $balance,
            ];

            $version++;
            $changes = ['payment_source_id' => $source->getKey(), ...$balances, 'balance_recorded_at' => $recordedAt, 'fund_version' => $version];
            if ($previous === null) {
                DB::table('company_cash_flow_accounts')->insert(['company_id' => $company->id, ...$changes]);
            } else {
                DB::table('company_cash_flow_accounts')->where('company_id', $company->id)->update($changes);
            }

            $this->lockEditing($company);

            if ($previous?->payment_source_id !== $source->getKey() || $previousBalances !== $balances) {
                $this->funds->recordManualEntry($company->id, $previousBalances, $balances, $editor->id);
                $this->resolutions->publish($editor, 'cash_account', 'Cash Flow balances updated');
            }

            return $this->recordedAccount($source, $balances, $recordedAt->toDateTimeString(), $version);
        }, 3);
    }

    private function editor(int $id): User
    {
        $editor = User::query()->lockForUpdate()->findOrFail($id);
        abort_unless($editor->hasPermission(Permission::CASH_FLOW_ACCOUNT_LINK), 403, 'Cash Flow editing is locked.');

        return $editor;
    }

    private function lockEditing(Company $company): void
    {
        User::query()->where('company_id', $company->id)->where('portal_access->cash_flow_account_link', true)
            ->update(['portal_access->cash_flow_account_link' => false]);
    }

    private function eligible(Company $company): Builder
    {
        return PaymentSource::query()->where('payment_sources.company_id', $company->getKey())
            ->where('kind', PaymentSourceKind::Bank->value)->active();
    }

    private function summary(PaymentSource $source): array
    {
        return [
            'id' => $source->getKey(),
            'name' => $source->name,
            'provider' => $source->provider,
            'last_four' => $source->last_four,
        ];
    }

    private function balances(?object $row): array
    {
        $balances = [];
        foreach (self::BALANCES as $field) {
            $amount = $row?->{$field} ?? ($field === 'coop_balance_cents' ? 0 : null);
            $balances[$field] = $amount === null ? null : (int) $amount;
        }

        return $balances;
    }

    private function recordedAccount(?PaymentSource $source, array $balances, ?string $recordedAt, int $version): array
    {
        return [
            ...($source === null ? ['id' => null, 'name' => null, 'provider' => null, 'last_four' => null] : $this->summary($source)),
            ...$balances,
            'company_fund_cents' => array_sum(array_intersect_key($balances, array_flip(self::ADDITIONAL_BALANCES))),
            'balance_recorded_at' => $recordedAt === null ? null : Carbon::parse($recordedAt)->toIso8601String(),
            'fund_version' => $version,
        ];
    }
}
