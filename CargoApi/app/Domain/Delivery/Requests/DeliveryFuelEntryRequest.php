<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Requests;

use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Shared\Http\Requests\ApiFormRequest;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class DeliveryFuelEntryRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'filled_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(BillingCutoff::TIMEZONE)->toDateString()],
            'litres' => ['present', 'nullable', 'numeric', 'min:0', 'max:5000'],
            'amount_cents' => ['present', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'paid_by_owner' => ['required', 'boolean'],
            'payment_source_id' => [
                'nullable', 'string', Rule::prohibitedIf($this->boolean('paid_by_owner')),
                Rule::exists('payment_sources', 'id')
                    ->where('company_id', app(Tenant::class)->id())
                    ->whereNull('deleted_at'),
            ],
            'receipt_no' => ['nullable', 'string', 'max:40'],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isEmpty() && ! $this->boolean('paid_by_owner')
                && (float) $this->input('litres') < 0.005 && (int) $this->input('amount_cents') === 0) {
                $validator->errors()->add('litres', 'Enter the litres or fuel amount.');
            }
        }];
    }

    /** @return array<string, mixed> */
    public function entry(): array
    {
        $data = $this->validated();

        return [
            ...$data,
            'litres' => $data['litres'] === null ? null : round((float) $data['litres'], 2),
            'payment_source_id' => $data['payment_source_id'] ?? null,
            'note' => $data['note'] ?? null,
        ];
    }
}
