<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Controllers;

use App\Domain\Dashboard\Services\CashFlowBankAccount;
use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

class CashFlowBankAccountController extends ApiController
{
    public function __construct(private readonly CashFlowBankAccount $accounts) {}

    public function index(Tenant $tenant): JsonResponse
    {
        $company = $tenant->company();
        abort_if($company === null, 403);

        return $this->payload($this->accounts->choices($company))->header('Cache-Control', 'private, no-store');
    }

    public function refund(Request $request, Tenant $tenant, CashFlowFunds $funds): JsonResponse
    {
        $company = $tenant->company();
        abort_if($company === null || $request->user()->company_id !== $company->id, 403);
        $data = $request->validate([
            'request_key' => ['required', 'uuid'],
            'source' => ['required', Rule::in(array_keys(CashFlowFunds::TRANSFER_DESTINATIONS))],
            'amount_cents' => ['required', 'integer', 'min:1', 'max:10000000000000'],
            'fund_version' => ['required', 'integer', 'min:0'],
        ]);

        $funds->refundToSavings(
            $request->user(), $data['request_key'], $data['source'], (int) $data['amount_cents'], (int) $data['fund_version'],
        );

        return $this->payload($this->accounts->linked($company));
    }

    public function update(Request $request, Tenant $tenant): JsonResponse
    {
        $company = $tenant->company();
        abort_if($company === null, 403);
        $data = $request->validate([
            'payment_source_id' => ['required', 'ulid'],
            'remaining_balance_cents' => ['required', 'integer', 'min:-10000000000000', 'max:10000000000000'],
            'cash_on_hand_cents' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000000000000'],
            'checking_balance_cents' => ['sometimes', 'nullable', 'integer', 'min:-10000000000000', 'max:10000000000000'],
            'savings_balance_cents' => ['sometimes', 'nullable', 'integer', 'min:-10000000000000', 'max:10000000000000'],
            'fund_version' => ['sometimes', 'integer', 'min:0'],
        ]);

        return $this->payload($this->accounts->link(
            $company,
            $request->user()->id,
            $data['payment_source_id'],
            (int) $data['remaining_balance_cents'],
            Arr::only($data, CashFlowBankAccount::ADDITIONAL_BALANCES),
            isset($data['fund_version']) ? (int) $data['fund_version'] : null,
        ));
    }
}
