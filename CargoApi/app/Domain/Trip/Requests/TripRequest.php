<?php

declare(strict_types=1);

namespace App\Domain\Trip\Requests;

use App\Domain\Pricing\Models\CustomerRate;
use App\Domain\Shared\Enums\CrewRole;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Http\Requests\ApiFormRequest;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trip\DTO\TripData;
use App\Domain\Trip\Models\DeliveryStore;
use App\Domain\Trip\Models\Trip;
use App\Domain\Trip\Requests\Concerns\GuardsTheTypedPrice;
use App\Domain\Trip\Services\TripFuelProjection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;

class TripRequest extends ApiFormRequest
{
    use GuardsTheTypedPrice;

    private const OFFICE_SETTABLE = [
        StatusValue::Scheduled->value,
        StatusValue::Assigned->value,
        StatusValue::InTransit->value,
        StatusValue::Pending->value,
        StatusValue::Cancelled->value,
        StatusValue::Delivered->value,
    ];

    private const PAYMENT_STATUSES = ['unpaid', 'paid', 'partial'];

    private const PAYMENT_FIELDS = ['payment_status', 'paid_cents', 'paid_on', 'payment_method', 'payment_reference'];

    public function rules(): array
    {
        $storesOnly = $this->routeIs('trips.delivery-stores.update');
        $storeRules = [
            'store_ids' => [$storesOnly ? 'present' : 'sometimes', 'array', 'list', 'max:50'],
            'store_ids.*' => ['required', 'ulid'],
        ];

        if ($storesOnly) {
            return $storeRules;
        }

        $required = $this->requiredOnCreate();
        $type = $this->input('trip_type') ?? $this->route('trip')?->trip_type;
        $optionalRoute = $this->usesOptionalRoute($type);

        return [
            'customer_id' => ['nullable', 'string', 'exists:customers,id'],
            'new_customer' => ['sometimes', 'nullable', 'array'],
            'new_customer.name' => ['required_with:new_customer', 'string', 'max:160'],
            'new_customer.contact' => ['required_with:new_customer', 'string', 'max:160'],
            'new_customer.address' => ['nullable', 'string', 'max:255'],
            'origin' => $optionalRoute ? ['sometimes', 'nullable', 'string', 'max:160'] : [$required, 'string', 'max:160'],
            'origin_lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:origin_lng'],
            'origin_lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:origin_lat'],
            'destination' => $optionalRoute ? ['sometimes', 'nullable', 'string', 'max:160'] : ($this->creating()
                ? ['required_without:store_ids', 'nullable', 'string', 'max:160']
                : ['sometimes', 'required', 'string', 'max:160']),
            'destination_lat' => ['nullable', 'numeric', 'between:-90,90', 'required_with:destination_lng'],
            'destination_lng' => ['nullable', 'numeric', 'between:-180,180', 'required_with:destination_lat'],
            'trip_type' => ['sometimes', Rule::in(['normal', 'stock_transfer', 'special'])],
            'store_description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'warehouse_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            ...$storeRules,
            'trip_categories' => ['sometimes', 'array', 'list', 'max:5'],
            'trip_categories.*' => ['required', 'string', 'max:48', 'distinct:ignore_case', 'not_regex:/^stock\s+transfer$/i'],
            'cargo' => [
                ...($this->creating() ? [] : ['sometimes']),
                'required_without:trip_categories', 'nullable', 'string', 'max:255',
            ],
            'weight_kg' => [$required, 'integer', 'min:0', 'max:60000'],
            'pieces' => ['sometimes', 'integer', 'min:1', 'max:9999'],
            'handling' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'additional_zone_id' => [
                'bail', 'nullable', 'ulid',
                Rule::exists('pricing_zones', 'id')
                    ->where('company_id', app(Tenant::class)->id())
                    ->where('status', StatusValue::Active->value)
                    ->whereNull('deleted_at'),
            ],
            'price_cents' => $this->priceRules(),
            'customer_rate_id' => ['sometimes', 'nullable', 'ulid', Rule::prohibitedIf(! config('cargo.customer_pricing_enabled'))],
            'driver_allowance_cents' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'helper_allowance_cents' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'driver_salary_cents' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'helper_salary_cents' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'allowance_cents' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:200000000'],
            'toll_cents' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'driver_id' => ['nullable', 'string', Rule::exists('drivers', 'id')->where('role', CrewRole::Driver->value)],
            'helper_ids' => ['sometimes', 'nullable', 'array', 'max:5'],
            'helper_ids.*' => ['string', 'distinct', 'exists:drivers,id', 'different:driver_id'],
            'vehicle_id' => ['nullable', 'string', 'exists:vehicles,id'],

            'truck_category_id' => [
                'nullable', 'string',
                Rule::exists('truck_categories', 'id')
                    ->where('company_id', app(Tenant::class)->id())
                    ->whereNull('deleted_at'),
            ],
            'truck_size_id' => [
                'nullable', 'string',
                Rule::exists('truck_sizes', 'id')
                    ->where('company_id', app(Tenant::class)->id())
                    ->whereNull('deleted_at'),
            ],
            'pricing_zone_id' => [
                'nullable', 'string',
                Rule::exists('pricing_zones', 'id')
                    ->where('company_id', app(Tenant::class)->id())
                    ->whereNull('deleted_at'),
            ],
            'status' => ['sometimes', Rule::in(self::OFFICE_SETTABLE)],
            'delivered_at' => ['nullable', 'date', 'before_or_equal:now'],
            'receiver_name' => ['nullable', 'string', 'max:120'],
            'payment_status' => ['sometimes', 'nullable', Rule::in(self::PAYMENT_STATUSES)],
            'paid_cents' => ['nullable', 'required_if:payment_status,partial', 'integer', 'min:1'],
            'paid_on' => ['nullable', 'date', 'before_or_equal:today'],
            'payment_method' => ['nullable', 'string', 'max:40'],
            'payment_reference' => ['nullable', 'string', 'max:80'],
            'pickup_place' => ['nullable', 'string', 'max:255'],
            'dropoff_place' => ['nullable', 'string', 'max:255'],
            'scheduled_at' => [$required, 'date'],
            'eta' => ['nullable', 'date', 'after_or_equal:scheduled_at'],
            'distance_total_m' => ['sometimes', 'integer', 'min:0'],
            'pre_trip_odometer_km' => ['sometimes', 'nullable', 'integer', 'between:0,9999999'],
            ...TripFuelProjection::inputRules(),
        ];
    }

    public function after(): array
    {
        if ($this->routeIs('trips.delivery-stores.update')) {
            return [];
        }

        return [$this->mustBeAllowedToPrice(...), $this->requireBookedCustomerRate(...), $this->oneHaulierOnly(...), $this->mayRecordPayment(...), function (Validator $validator): void {
            if ($this->input('status') !== StatusValue::Delivered->value) {
                return;
            }

            $scheduled = $this->input('scheduled_at') ?? $this->route('trip')?->scheduled_at;

            if ($scheduled === null) {
                return;
            }

            $scheduled = Carbon::parse($scheduled);

            if ($scheduled->isFuture()) {
                $validator->errors()->add('status', 'Only a trip that already happened can be entered as delivered.');

                return;
            }

            if ($this->filled('delivered_at') && Carbon::parse($this->input('delivered_at'))->lt($scheduled)) {
                $validator->errors()->add('delivered_at', 'It cannot have been delivered before it was scheduled.');
            }
        }];
    }

    private function requireBookedCustomerRate(Validator $validator): void
    {
        $trip = $this->route('trip');
        $customerId = $this->input('customer_id');
        $tripType = $this->input('trip_type') ?? $trip?->trip_type;
        if (! config('cargo.customer_pricing_enabled') || ! $this->filled('customer_id') || $validator->errors()->has('customer_id')
            || $trip?->customer_id === $customerId || $this->filled('new_customer') || $tripType === 'stock_transfer' || $this->filled('customer_rate_id')) {
            return;
        }

        if (CustomerRate::query()->bookable()->whereNull('rate_card_id')->where('customer_id', $customerId)->exists()) {
            $validator->errors()->add('customer_rate_id', 'Choose a rate from the selected customer’s rate card.');
        }
    }

    private function mayRecordPayment(Validator $validator): void
    {
        if (! in_array($this->input('payment_status'), ['paid', 'partial'], true)) {
            return;
        }

        abort_unless(
            (bool) $this->user()?->hasPermission('billing.manage'),
            403,
            'Only someone who manages Billing can record a payment on a trip.',
        );

        $delivered = $this->input('status') === StatusValue::Delivered->value
            || $this->route('trip')?->status === StatusValue::Delivered;

        if (! $delivered) {
            $validator->errors()->add('payment_status', 'Only a delivered trip has an invoice to pay.');
        }
    }

    private function oneHaulierOnly(Validator $validator): void
    {
        $trip = $this->route('trip');

        if (! $this->filled('vehicle_id') || $this->input('vehicle_id') === $trip?->vehicle_id) {
            return;
        }

        if ($this->filled('trucker_id') || $trip?->trucker_id !== null) {
            $validator->errors()->add(
                'vehicle_id',
                'A trucker is hauling this run in their own truck, so it cannot go out on a fleet unit as well. Release the trucker first.',
            );
        }
    }

    public function messages(): array
    {
        return [
            'driver_id.exists' => 'Pick someone from the driver roster to take the wheel.',
            'helper_ids.*.different' => 'A helper cannot be the same person as the driver.',
            'helper_ids.*.distinct' => 'The same helper is named twice.',
            'helper_ids.max' => 'A run can carry at most five helpers.',
            'eta.after_or_equal' => 'The ETA cannot be earlier than the scheduled departure.',
            'origin_lat.required_with' => 'A longitude needs its latitude.',
            'origin_lng.required_with' => 'A latitude needs its longitude.',
            'destination_lat.required_with' => 'A longitude needs its latitude.',
            'destination_lng.required_with' => 'A latitude needs its longitude.',
        ];
    }

    public function toData(): TripData
    {
        return TripData::fromArray($this->payload());
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        $payload = collect($this->withoutUnmovedPrice($this->validated()))
            ->except(['new_customer', 'store_ids', ...self::PAYMENT_FIELDS])
            ->all();

        if (array_key_exists('allowance_cents', $payload)) {
            $payload['driver_allowance_cents'] = null;
            $payload['helper_allowance_cents'] = null;
        }

        $trip = $this->route('trip');
        if (array_key_exists('notes', $payload) && blank($payload['notes']) && ! isset($payload['additional_zone_id'])) {
            $payload['additional_zone_id'] = null;
        }
        if (isset($payload['pre_trip_odometer_km']) && $trip?->end_odometer_km !== null
            && $trip->start_odometer_km === null && $payload['pre_trip_odometer_km'] > $trip->end_odometer_km) {
            throw ValidationException::withMessages(['pre_trip_odometer_km' => 'The starting odometer must be at most the ending reading.']);
        }

        $type = $payload['trip_type'] ?? $trip?->trip_type;
        if ($this->creating() && isset($payload['customer_id'], $payload['customer_rate_id']) && $type !== 'stock_transfer') {
            $rate = CustomerRate::query()->bookable()->where('customer_id', $payload['customer_id'])
                ->whereNotNull('route_fuel')->find($payload['customer_rate_id']);
            $origin = $rate?->customer?->tripOrigin();
            if ($origin !== null) {
                $city = trim(Str::beforeLast($rate->label, ' · '));
                if (strcasecmp(trim($payload['destination'] ?? ''), $city) !== 0) {
                    throw ValidationException::withMessages(['destination' => 'Choose the city covered by the selected truck rate.']);
                }
                $payload['origin'] = $origin['place'];
                $payload['origin_lat'] = $origin['lat'];
                $payload['origin_lng'] = $origin['lng'];
                $payload['destination'] = $city;
                $payload['destination_lat'] = $payload['destination_lng'] = null;
            }
        }
        if (blank($payload['cargo'] ?? null) && ($this->creating() || array_key_exists('cargo', $payload))
            && filled($payload['trip_categories'] ?? [])) {
            $payload['cargo'] = implode(', ', $payload['trip_categories']);
        }
        foreach ([
            'store_description' => ['stock_transfer', 'Store descriptions are only available for stock transfers.'],
            'warehouse_name' => ['special', 'Warehouse names are only available for special trips.'],
        ] as $field => [$allowedType, $message]) {
            if ($type === $allowedType) {
                continue;
            }

            if (isset($payload[$field])) {
                throw ValidationException::withMessages([$field => $message]);
            }

            if (isset($payload['trip_type'])) {
                $payload[$field] = null;
            }
        }

        if ($this->validated('store_ids') !== null) {
            $stops = $payload['delivery_stops'] = $this->deliveryStops($this->route('trip'));
            if ($stops !== [] && ! isset($payload['destination'])) {
                $last = $stops[array_key_last($stops)];
                $previous = $this->route('trip')?->delivery_stops ?? [];
                $destination = trim($last['address'] ?? '');
                $name = $last['name'] ?? '';
                if ($destination === '' && $name !== ($last['store_number'] ?? 'Store')) {
                    $destination = trim($name);
                }
                if ($destination !== '' && ($previous[array_key_last($previous)]['store_id'] ?? null) !== $last['store_id']) {
                    $payload['destination'] = $destination;
                    $payload['destination_lat'] ??= null;
                    $payload['destination_lng'] ??= null;
                }
            }
        } elseif (isset($payload['trip_type']) && $payload['trip_type'] !== 'normal') {
            $payload['delivery_stops'] = [];
        }

        if ($this->usesOptionalRoute($type)) {
            if ($this->creating()) {
                $payload['origin'] ??= '';
                $payload['destination'] ??= '';
            }

            $changedType = $trip !== null && $type !== $trip->trip_type;
            foreach (['origin', 'destination', 'cargo', 'handling', 'pickup_place', 'dropoff_place', 'store_description', 'warehouse_name'] as $field) {
                if (! array_key_exists($field, $payload) && ! $changedType) {
                    continue;
                }

                $value = array_key_exists($field, $payload) ? $payload[$field] : $trip->{$field};
                $payload[$field] = is_string($value) ? mb_strtoupper($value) : (in_array($field, ['origin', 'destination'], true) ? '' : null);
            }
        } else {
            foreach (['origin', 'destination'] as $field) {
                $value = array_key_exists($field, $payload) ? $payload[$field] : $trip?->{$field};
                if (blank($value)) {
                    throw ValidationException::withMessages([$field => "Enter a trip {$field}."]);
                }
            }
        }

        return $this->createdCustomer === null
            ? $payload
            : [...$payload, 'customer_id' => $this->createdCustomer];
    }

    private function usesOptionalRoute(mixed $type): bool
    {
        return in_array($type, ['stock_transfer', 'special'], true);
    }

    public function deliveryStops(?Trip $trip): array
    {
        $ids = $this->validated('store_ids');
        if ($ids === []) {
            return [];
        }

        if (($this->validated('trip_type') ?? $trip?->trip_type ?? 'normal') !== 'normal') {
            throw ValidationException::withMessages(['store_ids' => 'Delivery stores are only available for normal trips.']);
        }

        $saved = array_column($trip?->delivery_stops ?? [], null, 'store_id');
        $stores = DeliveryStore::query()->where('status', 'active')
            ->whereKey(array_diff($ids, array_keys($saved)))->get()->keyBy('id');

        $stops = [];
        foreach ($ids as $index => $id) {
            if (isset($saved[$id])) {
                $stops[] = $saved[$id];

                continue;
            }

            $store = $stores->get($id);
            if ($store === null) {
                throw ValidationException::withMessages(["store_ids.$index" => 'Choose an active store from your company.']);
            }

            $stops[] = [
                'store_id' => $store->id,
                'name' => $store->name ?: ($store->store_number ?: ($store->address ?: 'Store')),
                'store_number' => $store->store_number,
                'address' => $store->address ?? '',
            ];
        }

        return $stops;
    }

    /** @return array{amount_cents: int|null, paid_on: string|null, method: string|null, reference: string|null}|null */
    public function payment(): ?array
    {
        $status = $this->validated('payment_status');

        if (! in_array($status, ['paid', 'partial'], true)) {
            return null;
        }

        return [
            'amount_cents' => $status === 'partial' ? (int) $this->validated('paid_cents') : null,
            'paid_on' => $this->validated('paid_on'),
            'method' => $this->validated('payment_method'),
            'reference' => $this->validated('payment_reference'),
        ];
    }

    private ?string $createdCustomer = null;

    /** @return array<string, string>|null */
    public function newCustomer(): ?array
    {
        $fields = $this->validated('new_customer');

        return is_array($fields) && ($fields['name'] ?? '') !== '' ? $fields : null;
    }

    public function useCustomer(string $customerId): void
    {
        $this->createdCustomer = $customerId;
    }
}
