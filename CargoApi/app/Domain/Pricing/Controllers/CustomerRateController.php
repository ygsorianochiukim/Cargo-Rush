<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Controllers;

use App\Domain\Billing\Services\PricingService;
use App\Domain\Customer\Models\Customer;
use App\Domain\Pricing\Models\CustomerRate;
use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Pricing\Services\CustomerRateDrafts;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\RateBook;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class CustomerRateController extends ApiController
{
    public function customers(Request $request): JsonResponse
    {
        $customers = Customer::query()->select('id', 'name', 'contact')->orderBy('name')->orderBy('id')
            ->paginate($this->perPage($request));

        return $this->collection(JsonResource::collection($customers), $customers);
    }

    public function index(Request $request, Customer $customer, RateBook $rates, PricingService $pricing): JsonResponse
    {
        $user = $request->user();
        $canManage = $user->hasPermission('pricing.manage');
        $canSeeCrewRates = $canManage || $user->hasPermission('pricing.view');
        $query = $customer->rates()
            ->when($canSeeCrewRates, fn ($query) => $query->with('sourceBracket:id,driver_salary_cents,helper_salary_cents,allowance_cents'))
            ->orderBy('label')->orderBy('id');
        $entries = (clone $query)->bookable()->get();

        return $this->payload([
            'currency' => $rates->currency(),
            'uses_eisenlink_default' => $entries->isEmpty() && $customer->isEisenlink(),
            'uses_company_zones' => $entries->isEmpty() && $customer->isCdiCdo(),
            'fuel_preference' => $customer->rateFuelPreference(),
            'fuel_preview' => $pricing->customerRateFuelPreview($customer, $entries),
            'rates' => $entries->map(fn (CustomerRate $rate): array => $this->row($rate, $canSeeCrewRates))->all(),
            ...($canManage ? [
                'draft_rates' => $query->where('is_draft', true)->get()->map(fn (CustomerRate $rate): array => $this->row($rate, true))->all(),
            ] : []),
        ]);
    }

    public function saveFuelPreference(Request $request, Customer $customer, PricingService $pricing): JsonResponse
    {
        $data = $request->validate([
            'mode' => ['required', 'in:live,fixed,none'],
            'price_per_litre_cents' => ['exclude_unless:mode,fixed', 'required', 'integer', 'between:1,100000'],
        ]);

        $customer->forceFill(['customer_rate_fuel' => [
            'mode' => $data['mode'],
            'price_per_litre_cents' => isset($data['price_per_litre_cents']) ? (int) $data['price_per_litre_cents'] : null,
        ]])->saveOrFail();

        return $this->payload([
            ...$customer->rateFuelPreference(),
            'fuel_preview' => $pricing->customerRateFuelPreview($customer, $customer->rates()->bookable()->get()),
        ]);
    }

    public function copyBands(Customer $customer, CustomerRateDrafts $drafts): JsonResponse
    {
        return $this->payload($drafts->copyBandsToOtherCustomers($customer));
    }

    public function publishDraft(Customer $customer, string $rate): JsonResponse
    {
        $entry = $customer->rates()->findOrFail($rate);
        if ($entry->is_draft) {
            $entry->forceFill(['is_draft' => false])->saveOrFail();
        }

        return $this->noContent();
    }

    public function store(Request $request, Customer $customer): JsonResponse
    {
        $rate = $customer->rates()->create($this->validated($request));

        return $this->item(new JsonResource($this->row($rate, true)), status: 201);
    }

    public function update(Request $request, Customer $customer, string $rate): JsonResponse
    {
        $entry = $customer->rates()->findOrFail($rate);
        if ($entry->zone_rate !== null && ($entry->isTransferredBand() || $entry->copied_from_rate_id !== null) && $request->has('crew_rates')) {
            $crew = $request->validate([
                'crew_rates' => ['required', 'array:driver_salary_cents,helper_salary_cents,allowance_cents'],
                'crew_rates.driver_salary_cents' => ['nullable', 'integer', 'between:0,100000000'],
                'crew_rates.helper_salary_cents' => ['nullable', 'integer', 'between:0,100000000'],
                'crew_rates.allowance_cents' => ['nullable', 'integer', 'between:0,200000000'],
            ])['crew_rates'];
            $rules = $entry->zone_rate;
            $rules['bracket'] = array_replace($rules['bracket'], $crew);
            $entry->forceFill(['zone_rate' => $rules]);
        }
        $entry->update($this->validated($request));

        return $this->payload($this->row($entry, true));
    }

    public function destroy(Customer $customer, string $rate): JsonResponse
    {
        $customer->rates()->findOrFail($rate)->delete();

        return $this->noContent();
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'label' => ['required', 'string', 'max:160'],
            'amount_cents' => ['required', 'integer', 'between:0,100000000'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]) + ['notes' => null];
    }

    private function row(CustomerRate $rate, bool $canSeeCrewRates): array
    {
        $row = $rate->only(['id', 'label', 'amount_cents', 'notes']);
        if ($rate->copied_from_rate_id !== null) {
            $row['copied_band'] = true;
        }
        if ($rate->is_draft) {
            $row['is_draft'] = true;
        }
        if ($rate->route_fuel !== null) {
            $row['route_fuel'] = array_intersect_key($rate->route_fuel, array_flip(['baseline_cents', 'round_trip_m', 'km_per_litre']));
        }
        if ($rate->zone_rate !== null) {
            $zone = new PricingZone($rate->zone_rate['band']);
            $row['zoned'] = true;
            $row['transferred_band'] = $rate->isTransferredBand();
            $row['zone'] = [
                'code' => $zone->code,
                'name' => $zone->name,
                'band' => $zone->band(),
                'min_km' => $zone->min_km,
                'truck_category_id' => $rate->zone_rate['truck_category_id'] ?? null,
                'truck_size_id' => $rate->zone_rate['bracket']['truck_size_id'] ?? null,
            ];
        }
        if ($canSeeCrewRates) {
            $crewRates = $rate->cardCrewRates();
            if (array_filter($crewRates, fn (?int $amount): bool => $amount !== null) !== []) {
                $row['crew_rates'] = $crewRates;
            }
        }

        return $row;
    }
}
