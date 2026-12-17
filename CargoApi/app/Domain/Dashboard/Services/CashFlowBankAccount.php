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
    public function __construct(private readonly ShareholderResolutions $resolutions) {}

    public function linked(Company $company): ?array
    {
        $source = $this->eligible($company)
            ->join('company_cash_flow_accounts', 'payment_sources.id', '=', 'company_cash_flow_accounts.payment_source_id')
            ->where('company_cash_flow_accounts.company_id', $company->getKey())
            ->select('payment_sources.*', 'company_cash_flow_accounts.remaining_balance_cents', 'company_cash_flow_accounts.balance_recorded_at')
            ->withCasts(['remaining_balance_cents' => 'integer', 'balance_recorded_at' => 'datetime'])
            ->first();

        return $source === null ? null : $this->recordedAccount($source, $source->remaining_balance_cents, $source->balance_recorded_at);
    }

    public function choices(Company $company): array
    {
        return $this->eligible($company)->orderBy('name')->get()->map($this->summary(...))->all();
    }

    public function recordBudgetWithdrawal(string $companyId, int $amount): string
    {
        $company = Company::query()->lockForUpdate()->findOrFail($companyId);
        $account = DB::table('company_cash_flow_accounts')->where('company_id', $companyId)->first();
        if ($account?->remaining_balance_cents === null
            || $this->eligible($company)->lockForUpdate()->find($account->payment_source_id) === null) {
            throw ValidationException::withMessages(['funding_source' => 'Link an active bank account with a recorded balance in Cash Flow first.']);
        }

        DB::table('company_cash_flow_accounts')->where('company_id', $companyId)
            ->decrement('remaining_balance_cents', $amount);

        return $account->payment_source_id;
    }

    public function link(Company $company, int $editorId, string $sourceId, int $balance): array
    {
        return DB::transaction(function () use ($company, $editorId, $sourceId, $balance): array {
            $company = Company::query()->lockForUpdate()->findOrFail($company->getKey());
            $editor = User::query()->findOrFail($editorId);
            abort_unless($editor->hasPermission(Permission::CASH_FLOW_ACCOUNT_LINK), 403, 'Cash Flow account editing is locked.');

            $source = $this->eligible($company)->lockForUpdate()->find($sourceId);
            if ($source === null) {
                throw ValidationException::withMessages(['payment_source_id' => 'Choose an active company bank account.']);
            }

            $recordedAt = now();
            $previous = $this->linked($company);
            DB::table('company_cash_flow_accounts')->updateOrInsert(
                ['company_id' => $company->getKey()],
                ['payment_source_id' => $source->getKey(), 'remaining_balance_cents' => $balance, 'balance_recorded_at' => $recordedAt],
            );

            User::query()->where('company_id', $company->getKey())
                ->where('portal_access->cash_flow_account_link', true)
                ->update(['portal_access->cash_flow_account_link' => false]);

            if ($previous === null || $previous['id'] !== $source->getKey() || $previous['remaining_balance_cents'] !== $balance) {
                $this->resolutions->publish($editor, 'cash_account', 'Cash Flow bank account updated');
            }

            return $this->recordedAccount($source, $balance, $recordedAt);
        }, 3);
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

    private function recordedAccount(PaymentSource $source, ?int $balance, ?Carbon $recordedAt): array
    {
        return [
            ...$this->summary($source),
            'remaining_balance_cents' => $balance,
            'balance_recorded_at' => $recordedAt?->toIso8601String(),
        ];
    }
}
