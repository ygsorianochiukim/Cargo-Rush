<?php

declare(strict_types=1);

namespace App\Domain\Finance\Controllers;

use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Finance\Services\BudgetCategories;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BudgetCategoryController extends ApiController
{
    public function index(Tenant $tenant): JsonResponse
    {
        $company = Company::query()->findOrFail($tenant->id());

        return $this->payload(BudgetCategories::for($company))->header('Cache-Control', 'private, no-store');
    }

    public function save(Request $request, Tenant $tenant): JsonResponse
    {
        $input = $request->validate([
            'source' => ['required', Rule::in(array_keys(CashFlowFunds::PAYMENT_SOURCES))],
            'name' => ['required', 'string', 'max:60'],
            'previous' => ['sometimes', 'required', 'string', 'max:60'],
        ]);
        $company = $tenant->company();
        abort_if($company === null, 403);

        return $this->payload(BudgetCategories::save($company->id, $input['source'], $input['name'], $input['previous'] ?? null));
    }
}
