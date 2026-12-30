<?php

declare(strict_types=1);

namespace App\Domain\Finance\Requests;

use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Shared\Http\Requests\ApiFormRequest;
use Illuminate\Validation\Rule;

class OwnerCutoffSettleRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'start' => ['required', 'date'],
            'end' => ['required', 'date', 'after_or_equal:start'],
            'method' => ['sometimes', 'string', 'max:40'],
            'cleared' => ['sometimes', 'boolean'],
            'reference' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:255'],
            'occurred_on' => ['nullable', 'date'],
            'funding_source' => ['required_with:budget_subcategory', Rule::in(array_keys(CashFlowFunds::PAYMENT_SOURCES))],
            'budget_subcategory' => ['required_with:funding_source', 'string', 'max:60'],
        ];
    }

    public function messages(): array
    {
        return [
            'start.required' => 'Say which cutoff is being settled.',
            'end.required' => 'Say which cutoff is being settled.',
            'end.after_or_equal' => 'The cutoff cannot end before it starts.',
        ];
    }
}
