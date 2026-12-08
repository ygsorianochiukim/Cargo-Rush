<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Requests;

use App\Domain\Shared\Http\Requests\ApiFormRequest;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Validation\Rule;

class QuotePreviewRequest extends ApiFormRequest
{
    public function rules(): array
    {
        $hasRoute = $this->hasAny(['origin', 'destination']);
        $category = $this->input('truck_category_id');
        $category = is_string($category) ? $category : null;

        return [
            'distance_m' => ['sometimes', 'integer', 'min:0'],
            'distance_km' => ['sometimes', 'numeric', 'min:0'],
            'origin' => [Rule::requiredIf($hasRoute), 'array:lat,lng'],
            'origin.lat' => [Rule::requiredIf($hasRoute), 'numeric', 'between:-90,90'],
            'origin.lng' => [Rule::requiredIf($hasRoute), 'numeric', 'between:-180,180'],
            'destination' => [Rule::requiredIf($hasRoute), 'array:lat,lng'],
            'destination.lat' => [Rule::requiredIf($hasRoute), 'numeric', 'between:-90,90'],
            'destination.lng' => [Rule::requiredIf($hasRoute), 'numeric', 'between:-180,180'],
            'weight_kg' => ['sometimes', 'integer', 'min:0'],
            'drop_count' => ['sometimes', 'integer', 'between:1,1000'],
            'trip_type' => ['sometimes', Rule::in(['normal', 'stock_transfer', 'special'])],

            'truck_category_id' => [
                Rule::requiredIf($hasRoute), 'nullable', 'string',
                Rule::exists('truck_categories', 'id')
                    ->where('company_id', app(Tenant::class)->id())
                    ->whereNull('deleted_at'),
            ],

            'truck_size_id' => [
                Rule::requiredIf($hasRoute), 'nullable', 'string',
                Rule::exists('truck_sizes', 'id')
                    ->where('company_id', app(Tenant::class)->id())
                    ->whereNull('deleted_at'),
            ],

            'pricing_zone_id' => [
                'nullable', 'string',
                Rule::exists('pricing_zones', 'id')
                    ->where('company_id', app(Tenant::class)->id())
                    ->where(fn ($query) => $query->whereNull('truck_category_id')->orWhere('truck_category_id', $category))
                    ->whereNull('deleted_at'),
            ],
        ];
    }

    public function messages(): array
    {
        return ['pricing_zone_id.exists' => 'Choose a pricing zone for the selected truck class.'];
    }

    public function distanceMetres(): int
    {
        if ($this->filled('distance_km')) {
            return (int) round((float) $this->input('distance_km') * 1000);
        }

        return (int) $this->integer('distance_m');
    }
}
