<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Controllers;

use App\Domain\Billing\Services\PricingService;
use App\Domain\Customer\Models\Customer;
use App\Domain\Pricing\Models\CustomerRate;
use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Pricing\Services\CdiBands;
use App\Domain\Pricing\Services\CustomerRateDrafts;
use App\Domain\Pricing\Services\FreightDocuments;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\RateBook;
use App\Domain\Tenancy\Support\Tenant;
use Database\Seeders\CdiCustomerRateSeeder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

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
        $query = $customer->rates()->whereNull('rate_card_id')
            ->when($canSeeCrewRates, fn ($query) => $query->with('sourceBracket:id,driver_salary_cents,helper_salary_cents,allowance_cents'))
            ->orderBy('label')->orderBy('id');
        $entries = (clone $query)->bookable()->get();

        return $this->payload([
            'currency' => $rates->currency(),
            'trip_origin' => $customer->tripOrigin(),
            ...($customer->isSafeexpress() ? ['demurrage_hourly_cents' => $customer->demurrage_hourly_cents] : []),
            'can_edit_route_crew' => $canManage && $customer->isSafeexpress(),
            'uses_eisenlink_default' => $entries->isEmpty() && $customer->isEisenlink(),
            ...($customer->isCdiCdo() ? ['named_cards' => $customer->rateCards()->orderBy('name')
                ->with(['rates' => fn ($query) => $query->bookable()->orderBy('label')->orderBy('id')])
                ->get()->map(fn ($card) => [
                    'id' => $card->id, 'name' => $card->name,
                    'fuel_preview' => $pricing->customerRateFuelPreview($customer, $card->rates),
                    'rates' => $card->rates->map(fn ($rate) => $this->row($rate, $canSeeCrewRates))->all(),
                ])->all()] : []),
            'uses_company_zones' => $entries->isEmpty() && $customer->isCdiCdo(),
            'fuel_preference' => $customer->rateFuelPreference(),
            'fuel_preview' => $pricing->customerRateFuelPreview($customer, $entries),
            'rates' => $entries->map(fn (CustomerRate $rate): array => $this->row($rate, $canSeeCrewRates))->all(),
            ...($canManage ? [
                'draft_rates' => $query->where('is_draft', true)->get()->map(fn (CustomerRate $rate): array => $this->row($rate, true))->all(),
            ] : []),
        ]);
    }

    public function saveDemurrageFee(Request $request, Customer $customer): JsonResponse
    {
        abort_unless($customer->isSafeexpress(), 404);
        $data = $request->validate([
            'demurrage_hourly_cents' => ['present', 'nullable', 'integer', 'between:0,100000000'],
        ]);
        $customer->forceFill($data)->saveOrFail();

        return $this->payload(['demurrage_hourly_cents' => $customer->demurrage_hourly_cents]);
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

    public function downloadCdiSheet(Request $request, Customer $customer, Tenant $tenant, FreightDocuments $documents): Response
    {
        $slug = $customer->isCdiCdo() ? 'cdi' : Str::slug($customer->name);
        $company = $tenant->company();
        abort_if($company === null, 403);

        $cardId = $request->validate(['card_id' => ['sometimes', 'required', 'ulid']])['card_id'] ?? null;
        if ($cardId !== null) {
            abort_unless($customer->isCdiCdo(), 404);
            $card = $customer->rateCards()->findOrFail($cardId);
            $slug .= '-'.Str::slug($card->name);
            $pdf = $documents->cdiSheet($company, $customer, $card);
        } else {
            $pdf = $documents->cdiSheet($company, $customer);
        }

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="cargorush-'.$slug.'-trucking-rate-card.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function copyBands(Customer $customer, CustomerRateDrafts $drafts): JsonResponse
    {
        return $this->payload($drafts->copyBandsToOtherCustomers($customer));
    }

    public function initializeCdiCard(Customer $customer, CdiCustomerRateSeeder $seeder): JsonResponse
    {
        abort_unless($customer->isCdiCdo(), 404);

        try {
            $result = $seeder->copyTo($customer, independent: true);
        } catch (RuntimeException $error) {
            throw ValidationException::withMessages(['rates' => $error->getMessage()]);
        }

        return $this->payload(['added' => $result['new']]);
    }

    public function publishDraft(Customer $customer, string $rate): JsonResponse
    {
        $entry = $customer->rates()->findOrFail($rate);
        if ($entry->is_draft) {
            $entry->forceFill(['is_draft' => false])->saveOrFail();
        }

        return $this->noContent();
    }

    public function createCard(Request $request, Customer $customer): JsonResponse
    {
        abort_unless($customer->isCdiCdo(), 404);
        $name = $request->validate(['name' => ['required', 'string', 'max:100']])['name'];
        $card = DB::transaction(function () use ($customer, $name) {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            if ($customer->rateCards()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists()) {
                throw ValidationException::withMessages(['name' => 'A CDI rate card already has this name.']);
            }

            return $customer->rateCards()->create(['name' => $name]);
        });

        return $this->item(new JsonResource($card->only(['id', 'name'])), status: 201);
    }

    public function copyDefaultBands(Customer $customer, string $card, CdiBands $bands): JsonResponse
    {
        return $this->payload(['added' => $bands->copyDefault($customer, $card)]);
    }

    public function store(Request $request, Customer $customer, CdiBands $bands): JsonResponse
    {
        $data = $this->validated($request);
        if ($request->hasAny(['band', 'band_pricing'])) {
            abort_unless($customer->isCdiCdo(), 404);
            $input = $request->validate([
                'rate_card_id' => ['sometimes', 'required', 'ulid'],
                'band' => ['required', 'array:code,min_km,max_km,truck_category_id,truck_size_id'],
                'band.code' => ['required', 'string', 'max:20', 'alpha_dash:ascii'],
                'band.min_km' => ['required', 'integer', 'between:0,100000'],
                'band.max_km' => ['nullable', 'integer', 'gte:band.min_km', 'max:100000'],
                'band.truck_category_id' => ['nullable', 'ulid'],
                'band.truck_size_id' => ['nullable', 'ulid'],
            ]);
            $rate = $bands->create($customer, $input['rate_card_id'] ?? null, $data, $input['band'],
                $this->bandPrices($request), $request->has('crew_rates') ? $this->crewRates($request) : []);

            return $this->item(new JsonResource($this->row($rate, true)), status: 201);
        }
        $rate = $customer->rates()->make($data);
        if ($request->has('rate_card_id')) {
            abort_unless($customer->isCdiCdo(), 404);
            $id = $request->validate(['rate_card_id' => ['required', 'ulid']])['rate_card_id'];
            $rate->rate_card_id = $customer->rateCards()->findOrFail($id)->id;
        }
        $rate->saveOrFail();

        return $this->item(new JsonResource($this->row($rate, true)), status: 201);
    }

    public function update(Request $request, Customer $customer, string $rate): JsonResponse
    {
        $entry = DB::transaction(function () use ($request, $customer, $rate): CustomerRate {
            $entry = $customer->rates()->lockForUpdate()->findOrFail($rate);
            $rules = $entry->zone_rate;
            $editableBand = $rules !== null && ($entry->isTransferredBand() || $entry->copied_from_rate_id !== null);
            $editableRoute = $rules === null && $entry->route_fuel !== null && $customer->isSafeexpress();
            if (($editableBand || $editableRoute) && $request->has('crew_rates')) {
                $crew = $this->crewRates($request);
                if ($editableRoute) {
                    $route = $entry->route_fuel;
                    $route['crew_rates'] = array_replace($route['crew_rates'] ?? [], array_map(
                        fn ($amount): ?int => $amount === null ? null : (int) $amount, $crew,
                    ));
                    $entry->route_fuel = $route;
                } else {
                    $rules['bracket'] = array_replace($rules['bracket'], $crew);
                }
            }
            if ($request->has('band_pricing')) {
                abort_unless(isset($rules['company_band']), 422, 'Select an independent band to edit these prices.');
                $band = $this->bandPrices($request);
                $rules['diesel_baseline_cents'] = (int) $band['diesel_baseline_cents'];
                unset($band['diesel_baseline_cents']);
                $rules['bracket'] = array_replace($rules['bracket'], array_map('intval', $band));
            }
            $entry->forceFill(['zone_rate' => $rules])->fill($this->validated($request))->saveOrFail();

            return $entry;
        });

        return $this->payload($this->row($entry, true));
    }

    public function destroy(Customer $customer, string $rate): JsonResponse
    {
        DB::transaction(function () use ($customer, $rate): void {
            Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $entry = $customer->rates()->lockForUpdate()->findOrFail($rate);
            if ($entry->rate_card_id === null && isset($entry->zone_rate['company_band']) && $customer->rates()->whereNull('rate_card_id')->bookable()->count() === 1) {
                throw ValidationException::withMessages(['rates' => 'Keep at least one active band rate to retain its separate card.']);
            }
            $entry->delete();
        });

        return $this->noContent();
    }

    private function crewRates(Request $request): array
    {
        return $request->validate([
            'crew_rates' => ['required', 'array:driver_salary_cents,helper_salary_cents,allowance_cents'],
            'crew_rates.driver_salary_cents' => ['nullable', 'integer', 'between:0,100000000'],
            'crew_rates.helper_salary_cents' => ['nullable', 'integer', 'between:0,100000000'],
            'crew_rates.allowance_cents' => ['nullable', 'integer', 'between:0,200000000'],
        ])['crew_rates'];
    }

    private function bandPrices(Request $request): array
    {
        return $request->validate([
            'band_pricing' => ['required', 'array:per_km_cents,per_kg_cents,minimum_cents,diesel_step_cents,diesel_baseline_cents'],
            'band_pricing.per_km_cents' => ['required', 'integer', 'between:0,100000000'],
            'band_pricing.per_kg_cents' => ['required', 'integer', 'between:0,100000000'],
            'band_pricing.minimum_cents' => ['required', 'integer', 'between:0,100000000'],
            'band_pricing.diesel_step_cents' => ['required', 'integer', 'between:0,100000000'],
            'band_pricing.diesel_baseline_cents' => ['required', 'integer', 'between:1,100000'],
        ])['band_pricing'];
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
            $row['route_fuel'] = array_intersect_key($rate->route_fuel, array_flip(['baseline_cents', 'round_trip_m', 'km_per_litre', 'origin']));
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
                'max_km' => $zone->max_km === null ? null : $zone->max_km - 1,
                'truck_category_id' => $rate->zone_rate['truck_category_id'] ?? null,
                'truck_size_id' => $rate->zone_rate['bracket']['truck_size_id'] ?? null,
            ];
            if (isset($rate->zone_rate['company_band'])) {
                $row['band_pricing'] = array_intersect_key($rate->zone_rate['bracket'], array_flip([
                    'per_km_cents', 'per_kg_cents', 'minimum_cents', 'diesel_step_cents',
                ])) + ['diesel_baseline_cents' => $rate->zone_rate['diesel_baseline_cents']];
            }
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
