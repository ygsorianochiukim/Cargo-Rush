<?php

declare(strict_types=1);

namespace App\Domain\Finance\Requests;

use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Shared\Http\Requests\ApiFormRequest;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Validation\Rule;

class ScheduledExpenseRequest extends ApiFormRequest
{
    public function rules(): array
    {
        $required = $this->requiredOnCreate();
        $today = now(BillingCutoff::TIMEZONE)->toDateString();

        return [
            'category_id' => [
                $required, 'ulid', Rule::exists('expense_categories', 'id')
                    ->where('company_id', app(Tenant::class)->id())->whereNull('deleted_at'),
            ],
            'name' => [$required, 'string', 'max:120'],
            'payee' => ['nullable', 'string', 'max:120'],
            'amount_cents' => [$required, 'integer', 'min:1', 'max:999999999999'],
            'is_vatable' => ['sometimes', 'boolean'],
            'interval_months' => [$required, 'integer', Rule::in([1, 3, 12])],
            'next_due_on' => [$required, 'date_format:Y-m-d', 'after_or_equal:'.$today],
            'active' => ['sometimes', 'boolean'],
        ];
    }
}
