<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Controllers;

use App\Domain\Dashboard\Services\CashFlowBankAccount;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class CashFlowBankAccountController extends ApiController
{
    public function __construct(private readonly CashFlowBankAccount $accounts) {}

    public function index(Tenant $tenant): JsonResponse
    {
        $company = $tenant->company();
        abort_if($company === null, 403);

        return $this->payload($this->accounts->choices($company))->header('Cache-Control', 'private, no-store');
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
