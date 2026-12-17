<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Controllers;

use App\Domain\Billing\Services\PricingService;
use App\Domain\Billing\Services\TaxService;
use App\Domain\Pricing\DTO\QuoteBreakdown;
use App\Domain\Pricing\Models\CustomerRate;
use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Pricing\Models\TruckCategory;
use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Pricing\Requests\DieselPriceRequest;
use App\Domain\Pricing\Requests\PricingCardRequest;
use App\Domain\Pricing\Requests\PricingZoneRequest;
use App\Domain\Pricing\Requests\QuotePreviewRequest;
use App\Domain\Pricing\Requests\QuoteRouteRequest;
use App\Domain\Pricing\Requests\TruckCategoryRequest;
use App\Domain\Pricing\Requests\TruckSizeRequest;
use App\Domain\Pricing\Resources\DieselPriceResource;
use App\Domain\Pricing\Resources\PricingBracketResource;
use App\Domain\Pricing\Resources\PricingZoneResource;
use App\Domain\Pricing\Resources\TruckCategoryResource;
use App\Domain\Pricing\Resources\TruckSizeResource;
use App\Domain\Pricing\Services\PricingZoneService;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trip\Services\RoadDistance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class PricingController extends ApiController
{
    public function __construct(
        private readonly PricingZoneService $zones,
        private readonly PricingService $pricing,
        private readonly Tenant $tenant,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $zones = $this->zones->list($this->filters($request));

        return $this->collection(PricingZoneResource::collection($zones), $zones);
    }

    public function card(): JsonResponse
    {
        $brackets = $this->zones->card();

        return $this->collection(PricingBracketResource::collection($brackets), $brackets);
    }

    public function saveCard(PricingCardRequest $request): JsonResponse
    {
        $brackets = $this->zones->saveCard($request->brackets());

        return $this->collection(PricingBracketResource::collection($brackets), $brackets);
    }

    public function truckCategories(Request $request): JsonResponse
    {
        $categories = TruckCategory::query()
            ->withCount(['brackets', 'vehicles'])
            ->when($request->boolean('active'), fn ($query) => $query->active())
            ->inCardOrder()
            ->get();

        return $this->collection(TruckCategoryResource::collection($categories), $categories);
    }

    public function storeTruckCategory(TruckCategoryRequest $request): JsonResponse
    {
        return $this->item(
            new TruckCategoryResource($this->zones->createTruckCategory($request->toAttributes())),
            status: 201,
        );
    }

    public function updateTruckCategory(
        TruckCategoryRequest $request,
        TruckCategory $truckCategory,
    ): JsonResponse {
        $truckCategory->update($request->toAttributes());

        return $this->item(new TruckCategoryResource($truckCategory->refresh()));
    }

    public function truckSizes(Request $request): JsonResponse
    {
        $sizes = TruckSize::query()
            ->withCount('vehicles')
            ->when($request->boolean('active'), fn ($query) => $query->active())
            ->smallestFirst()
            ->get();

        return $this->collection(TruckSizeResource::collection($sizes), $sizes);
    }

    public function storeTruckSize(TruckSizeRequest $request): JsonResponse
    {
        return $this->item(
            new TruckSizeResource($this->zones->createTruckSize($request->toAttributes())),
            status: 201,
        );
    }

    public function updateTruckSize(TruckSizeRequest $request, TruckSize $truckSize): JsonResponse
    {
        $truckSize->update($request->toAttributes());
        $truckSize->sizeUnsizedVehicles();

        return $this->item(new TruckSizeResource($truckSize->refresh()));
    }

    public function destroyTruckSize(TruckSize $truckSize): JsonResponse
    {
        if ($this->zones->deleteTruckSize($truckSize)) {
            return $this->noContent();
        }

        return $this->item(
            new TruckSizeResource($truckSize->refresh()),
            meta: [
                'retired' => true,
                'reason' => 'This size is on the rate card, units, or trips, so it has been retired.',
            ],
        );
    }

    public function destroyTruckCategory(TruckCategory $truckCategory): JsonResponse
    {
        if ($this->zones->deleteTruckCategory($truckCategory)) {
            return $this->noContent();
        }

        return $this->item(
            new TruckCategoryResource($truckCategory->refresh()),
            meta: [
                'retired' => true,
                'reason' => 'This category is on the rate card or on units in the fleet, so it has '
                    .'been retired rather than deleted. Existing prices are untouched.',
            ],
        );
    }

    public function show(PricingZone $zone): JsonResponse
    {
        return $this->item(new PricingZoneResource($zone->load('brackets')));
    }

    public function store(PricingZoneRequest $request): JsonResponse
    {
        return $this->item(
            new PricingZoneResource($this->zones->create($request->toData())),
            status: 201,
        );
    }

    public function update(PricingZoneRequest $request, PricingZone $zone): JsonResponse
    {
        return $this->item(new PricingZoneResource($this->zones->update($zone, $request->toData())));
    }

    public function destroy(PricingZone $zone): JsonResponse
    {
        $this->zones->delete($zone);

        return $this->noContent();
    }

    public function diesel(): JsonResponse
    {
        return $this->payload([
            ...$this->zones->dieselState(),
            'history' => DieselPriceResource::collection($this->zones->dieselHistory())->resolve(),
        ]);
    }

    public function storeDiesel(DieselPriceRequest $request): JsonResponse
    {
        $price = $this->zones->recordDiesel($request->validated(), $request->user()?->id);

        return $this->item(new DieselPriceResource($price), status: 201);
    }

    public function quoteSettings(): JsonResponse
    {
        return $this->payload([
            'additional_drop_cents' => $this->tenant->company()?->quote_additional_drop_cents ?? 0,
            'currency' => (string) config('cargo.currency', 'PHP'),
        ]);
    }

    public function saveQuoteSettings(Request $request): JsonResponse
    {
        $company = $this->tenant->company();
        abort_if($company === null, 403);

        $settings = $request->validate(['additional_drop_cents' => ['required', 'integer', 'between:0,100000000']]);
        $company->forceFill(['quote_additional_drop_cents' => $settings['additional_drop_cents']])->saveOrFail();

        return $this->quoteSettings();
    }

    public function quoteRoute(QuoteRouteRequest $request, RoadDistance $roads): JsonResponse
    {
        $route = $roads->route(...$request->routeCoordinates());
        if ($route['metres'] <= 0) {
            throw ValidationException::withMessages(['destination' => 'Choose locations farther apart, or enter a road distance.']);
        }

        return $this->payload([
            'distance_m' => $route['metres'],
            'distance_source' => $route['source'],
            'path' => $route['path'],
        ]);
    }

    public function quote(QuotePreviewRequest $request, RoadDistance $roads, TaxService $tax): JsonResponse
    {
        $distance = ['metres' => $request->distanceMetres(), 'source' => 'manual'];
        if ($request->has('origin')) {
            $distance = $roads->between(...$request->routeCoordinates());
            if ($distance['source'] === 'estimate' && $request->has('driving_distance_m')) {
                $distance = ['metres' => $request->integer('driving_distance_m'), 'source' => 'driving'];
            }
            if ($distance['metres'] <= 0) {
                throw ValidationException::withMessages(['destination' => 'Choose locations farther apart, or enter a road distance.']);
            }
        }

        $rate = null;
        $customerRateReason = null;
        $customerId = config('cargo.customer_pricing_enabled') ? $request->validated('customer_id') : null;
        $tripType = $request->validated('trip_type');
        $categoryId = $request->validated('truck_category_id');
        $sizeId = $request->validated('truck_size_id');
        if ($request->filled('customer_rate_id')) {
            $rate = CustomerRate::query()->bookable()->where('customer_id', $customerId)
                ->find($request->validated('customer_rate_id'));
            if ($rate === null || $tripType === 'stock_transfer') {
                throw ValidationException::withMessages(['customer_rate_id' => 'Choose an available rate from this customer’s rate card.']);
            }
        } elseif ($customerId !== null && $tripType !== 'stock_transfer') {
            [$rate, $customerRateReason] = $this->pricing->matchCustomerRate($customerId, $distance['metres'], $categoryId, $sizeId);
        }

        $weightKg = $request->integer('weight_kg');
        $breakdown = match (true) {
            $rate !== null => $this->pricing->breakdownForCustomerRate($rate, $distance['metres'], $weightKg, $categoryId, $sizeId),
            $customerRateReason !== null => QuoteBreakdown::unzoned(
                $this->pricing->kilometres($distance['metres']), $weightKg, $this->pricing->currency(), $customerRateReason,
            ),
            default => $this->pricing->breakdownFor(
                distanceM: $distance['metres'],
                weightKg: $weightKg,
                truckCategoryId: $categoryId,
                truckSizeId: $sizeId,
                zoneId: $request->input('pricing_zone_id'),
                pinned: $request->filled('pricing_zone_id'),
                tripType: $tripType,
                customerId: $customerId,
            ),
        };

        $dropCount = (int) $request->integer('drop_count', 1);
        $additionalDrops = $dropCount - 1;
        $dropRate = $this->tenant->company()?->quote_additional_drop_cents ?? 0;
        $dropCharge = $additionalDrops * $dropRate;
        $cents = $breakdown->cents === null ? null : $breakdown->cents + $dropCharge;
        $charges = $cents === null ? null : $tax->on($cents);
        $quote = $breakdown->toArray();
        if (! $request->user()->hasPermission('pricing.view') && ! $request->user()->hasPermission('pricing.manage')) {
            unset($quote['crew_defaults']);
        }

        return $this->payload([
            ...$quote,
            ...($customerId === null ? [] : ['customer_rate_id' => $rate?->id, 'customer_rate_label' => $rate?->label]),
            'trip_rate_cents' => $breakdown->cents,
            'cents' => $cents,
            'drops' => [
                'count' => $dropCount,
                'additional_count' => $additionalDrops,
                'rate_cents' => $dropRate,
                'charge_cents' => $cents === null ? null : $dropCharge,
            ],
            'distance_m' => $distance['metres'],
            'distance_source' => $distance['source'],
            'net_cents' => $charges?->net_cents,
            'vat_cents' => $charges?->vat_cents,
            'total_cents' => $charges?->grossCents(),
        ]);
    }
}
