<?php

declare(strict_types=1);

namespace App\Domain\Vehicle\Requests;

use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Enums\VehicleArrangement;
use App\Domain\Shared\Http\Requests\ApiFormRequest;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Vehicle\DTO\VehicleData;
use Illuminate\Validation\Rule;

class VehicleRequest extends ApiFormRequest
{
    public function rules(): array
    {
        $required = $this->requiredOnCreate();
        $vehicle = $this->route('vehicle');
        $plateRules = [$required, 'string', 'max:20'];

        if ($vehicle === null || $this->input('plate') !== $vehicle->plate) {
            $plateRules[] = Rule::unique('vehicles', 'plate')->ignore($vehicle);
        }

        return [
            'plate' => $plateRules,
            'model' => [$required, 'string', 'max:80'],
            'registration_no' => [$required, 'string', 'max:60'],
            'capacity_kg' => [$required, 'integer', 'min:0', 'max:60000'],
            'status' => ['sometimes', Rule::in(StatusValue::values())],
            'driver_id' => ['nullable', 'string', 'exists:drivers,id'],
            'odometer_km' => ['sometimes', 'integer', 'min:0'],
            'next_service_km' => ['sometimes', 'integer', 'min:0'],

            'arrangement' => ['sometimes', Rule::in(VehicleArrangement::values())],

            'wheels' => ['nullable', 'integer', 'min:4', 'max:22'],

            'truck_category_id' => [
                'nullable', 'string',
                Rule::exists('truck_categories', 'id')
                    ->where('company_id', app(Tenant::class)->id())
                    ->whereNull('deleted_at'),
            ],

            'chiller_profile' => ['nullable', 'array:truck_size_id,truck_category_id', 'required_array_keys:truck_size_id,truck_category_id'],
            'chiller_profile.truck_size_id' => ['required_with:chiller_profile', 'ulid',
                Rule::exists('truck_sizes', 'id')->where('company_id', app(Tenant::class)->id())->whereNull('deleted_at')],
            'chiller_profile.truck_category_id' => ['required_with:chiller_profile', 'ulid',
                Rule::exists('truck_categories', 'id')->where('company_id', app(Tenant::class)->id())->whereNull('deleted_at')],

            'truck_size_id' => [
                'nullable', 'string',
                Rule::exists('truck_sizes', 'id')
                    ->where('company_id', app(Tenant::class)->id())
                    ->whereNull('deleted_at'),
            ],

            'owner_name' => ['nullable', 'string', 'max:120'],
            'owner_contact' => ['nullable', 'string', 'max:40'],

            'rent_cents' => ['nullable', 'integer', 'min:0'],
            'rent_due_day' => ['nullable', 'integer', 'between:1,31'],

            'share_bp' => ['nullable', 'integer', 'min:0', 'max:5000'],

            'owner_trucker_id' => [
                'nullable', 'string',
                Rule::exists('truckers', 'id')->where('company_id', app(Tenant::class)->id()),
            ],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            $vehicle = $this->route('vehicle');

            if ($this->hasAny(['truck_category_id', 'chiller_profile'])) {
                $primary = $this->input('truck_category_id', $vehicle?->truck_category_id);
                $secondary = $this->input('chiller_profile', $vehicle?->chiller_profile);
                if ($primary !== null && $primary === ($secondary['truck_category_id'] ?? null)) {
                    $validator->errors()->add('truck_category_id', 'Choose different primary and secondary truck categories.');
                }
            }

            if ($this->has('next_service_km') && ! $validator->errors()->hasAny(['next_service_km', 'odometer_km'])) {
                $service = $this->integer('next_service_km');
                $odometer = $this->integer('odometer_km', $vehicle?->odometer_km ?? 0);

                if ($service > 0 && $service !== $vehicle?->next_service_km && $service < $odometer) {
                    $validator->errors()->add(
                        'next_service_km',
                        'The next service reading must be at or beyond the current odometer.',
                    );
                }
            }

            if ($validator->errors()->has('arrangement')) {
                return;
            }

            $terms = $this->has('arrangement')
                ? VehicleArrangement::from($this->input('arrangement'))
                : ($vehicle?->terms() ?? VehicleArrangement::Owned);
            $owner = $this->has('owner_trucker_id') ? $this->input('owner_trucker_id') : $vehicle?->owner_trucker_id;

            if ($terms->sharesRevenue() && $this->hasAny(['arrangement', 'owner_trucker_id']) && blank($owner)) {
                $validator->errors()->add(
                    'owner_trucker_id',
                    'Select the truck owner who receives the share. Add them under Owners if needed.',
                );
            }
        });
    }

    public function toData(): VehicleData
    {
        return VehicleData::fromArray($this->validated());
    }
}
