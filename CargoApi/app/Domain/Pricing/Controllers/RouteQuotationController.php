<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Controllers;

use App\Domain\Marketing\Services\WebsiteQuoteDocument;
use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Pricing\Services\FreightDocuments;
use App\Domain\Pricing\Services\PricingZoneService;
use App\Domain\Pricing\Services\TruckingChargeTerms;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trip\Services\RoadDistance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RouteQuotationController extends ApiController
{
    private const MAX_DROP_OFFS = 11;

    public function __construct(private readonly PricingZoneService $zones) {}

    public function options(Tenant $tenant): JsonResponse
    {
        $company = $tenant->company();
        abort_if($company === null, 403);

        return $this->optionsFor($company, portal: false);
    }

    public function portalOptions(): JsonResponse
    {
        return $this->optionsFor($this->portalCompany(), portal: true);
    }

    public function portalTruckingCharges(Request $request): JsonResponse
    {
        return $this->truckingChargeSchedule($this->portalCompany(), $request);
    }

    public function truckingCharges(Tenant $tenant, Request $request): JsonResponse
    {
        $company = $tenant->company();
        abort_if($company === null, 403);

        return $this->truckingChargeSchedule($company, $request);
    }

    private function truckingChargeSchedule(Company $company, Request $request): JsonResponse
    {
        $selection = $request->validate([
            'truck_name' => ['nullable', 'string', 'max:240'],
            'truck_size_id' => ['nullable', 'ulid'],
            'provisional_rates' => ['sometimes', 'boolean'],
        ]);

        return $this->payload(TruckingChargeTerms::schedule($company, $selection['truck_name'] ?? null,
            truckId: $selection['truck_size_id'] ?? null, provisional: $request->boolean('provisional_rates')));
    }

    public function portalRateCard(Request $request, Tenant $tenant, FreightDocuments $documents): Response
    {
        $company = $this->portalCompany();
        $sizes = $this->truckSizes($company)->hasQuotationRates()->get();
        $pdf = $tenant->use($company, fn () => $documents->truckingSheet($company, $sizes));
        $disposition = $request->boolean('download') ? 'attachment' : 'inline';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="cargorush-trucking-rate-card.pdf"',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function portalSettings(Tenant $tenant): JsonResponse
    {
        return $this->optionsFor($this->portalSettingsCompany($tenant), portal: false, includeCharges: true);
    }

    public function savePortalSettings(Request $request, Tenant $tenant): JsonResponse
    {
        $company = $this->portalSettingsCompany($tenant);
        $this->persistRates($request, $company);

        return $this->optionsFor($company, portal: false, includeCharges: true);
    }

    public function saveTruckingCharges(Request $request, Tenant $tenant): JsonResponse
    {
        $company = $this->portalSettingsCompany($tenant);
        $groups = DB::transaction(function () use ($company, $request): array {
            $locked = Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();
            $sizes = $this->truckSizes($locked)->get(['id', 'name', 'cbm']);
            $groups = TruckingChargeTerms::groups($locked, sizes: $sizes);
            $values = $request->validate(TruckingChargeTerms::rules($groups))['values'];
            $locked->trucking_charge_overrides = array_replace($locked->trucking_charge_overrides ?? [],
                array_map(fn ($value) => $value === null ? null : (int) $value, $values));
            $locked->saveOrFail();

            return TruckingChargeTerms::groups($locked, sizes: $sizes);
        });

        return $this->payload($groups);
    }

    private function optionsFor(Company $company, bool $portal, bool $includeCharges = false): JsonResponse
    {
        $sizes = $this->truckSizes($company);
        if ($portal) {
            $sizes->hasQuotationRates();
        }

        $vehicles = $sizes->get([
            'id', 'name', 'cbm', 'quotation_pricing_mode', 'quotation_per_km_cents', 'quotation_distance_tier', 'quotation_weight_tier',
        ]);

        return $this->payload([
            'origin' => ['place' => $company->name, 'lat' => $company->latitude, 'lng' => $company->longitude],
            'truck_sizes' => $vehicles->map(function (TruckSize $size) use ($portal): array {
                $rate = $size->toArray();
                $mode = $size->quotationPricingMode();
                $rate['quotation_pricing_mode'] = $mode;
                if ($portal && $mode === 'weight') {
                    $rate['quotation_per_km_cents'] = $rate['quotation_distance_tier'] = null;
                } elseif ($portal && $mode === 'distance') {
                    $rate['quotation_weight_tier'] = null;
                }

                return $rate;
            }),
            'max_drop_offs' => self::MAX_DROP_OFFS,
            'truck_routing_available' => (string) config('cargo.routing.ors_key') !== '',
            ...($includeCharges ? ['trucking_charges' => TruckingChargeTerms::groups($company, sizes: $vehicles)] : []),
            ...($portal ? [] : ['used_by_portal' => $company->isActive() && $company->code === config('cargo.quotations.company_code')]),
        ]);
    }

    /** @return Builder<TruckSize> */
    private function truckSizes(Company $company): Builder
    {
        return TruckSize::acrossCompanies()->where('company_id', $company->id)->active()->smallestFirst();
    }

    public function saveRates(Request $request, Tenant $tenant): JsonResponse
    {
        $company = $tenant->company();
        abort_if($company === null, 403);
        $this->persistRates($request, $company);

        return $this->optionsFor($company, portal: false);
    }

    private function persistRates(Request $request, Company $company): void
    {
        $rules = [
            'rates' => ['required_without:new_truck_sizes', 'array', 'list', 'max:500'],
            'rates.*' => ['required', 'array:id,quotation_pricing_mode,quotation_per_km_cents,quotation_distance_tier,quotation_weight_tier'],
            'rates.*.id' => ['required', 'ulid', 'distinct'],
            'rates.*.quotation_per_km_cents' => ['sometimes', 'nullable', 'integer', 'between:1,99999999'],
            'new_truck_sizes' => ['required_without:rates', 'array', 'list', 'max:500'],
            'new_truck_sizes.*' => ['required', 'array:name,cbm,quotation_pricing_mode,quotation_per_km_cents,quotation_distance_tier,quotation_weight_tier'],
            'new_truck_sizes.*.name' => ['required', 'string', 'max:60', 'distinct:ignore_case'],
            'new_truck_sizes.*.cbm' => ['required', 'integer', 'between:1,200'],
            'new_truck_sizes.*.quotation_per_km_cents' => ['required_without_all:new_truck_sizes.*.quotation_weight_tier,new_truck_sizes.*.quotation_pricing_mode', 'nullable', 'integer', 'between:1,99999999'],
        ];
        foreach (['rates.*', 'new_truck_sizes.*'] as $row) {
            $distance = "$row.quotation_distance_tier";
            $weight = "$row.quotation_weight_tier";
            $rules += [
                "$row.quotation_pricing_mode" => ['sometimes', 'required', 'in:distance,weight,combined,hidden'],
                $distance => ['nullable', 'array:included_metres,base_cents', 'required_array_keys:included_metres,base_cents'],
                "$distance.included_metres" => ['required_with:'.$distance, 'integer', 'between:1,40000000'],
                "$distance.base_cents" => ['required_with:'.$distance, 'integer', 'between:0,99999999'],
                $weight => ['nullable', 'array:included_grams,base_cents,per_kg_cents', 'required_array_keys:included_grams,base_cents,per_kg_cents'],
                "$weight.included_grams" => ['required_with:'.$weight, 'integer', 'between:1,100000000'],
                "$weight.base_cents" => ['required_with:'.$weight, 'integer', 'between:0,99999999'],
                "$weight.per_kg_cents" => ['required_with:'.$weight, 'integer', 'between:0,99999999'],
            ];
        }
        $data = $request->validate($rules, [
            'new_truck_sizes.*.name.distinct' => 'Enter a different name for each new vehicle type.',
        ]);

        DB::transaction(function () use ($data, $company): void {
            foreach ($data['new_truck_sizes'] ?? [] as $size) {
                $this->validatePricingMode(new TruckSize($size));
                $this->zones->createTruckSize($this->normalizeTiers($size));
            }

            $rates = $data['rates'] ?? [];
            $ids = array_column($rates, 'id');
            $sizes = TruckSize::query()->where('company_id', $company->id)->active()
                ->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($sizes->count() !== count($ids)) {
                throw ValidationException::withMessages(['rates' => 'One or more truck sizes are unavailable. Reload the settings and try again.']);
            }

            foreach ($rates as $rate) {
                $size = $sizes[$rate['id']];
                unset($rate['id']);
                $size->fill($this->normalizeTiers($rate));
                $this->validatePricingMode($size);
                $size->saveOrFail();
            }
        });
    }

    private function validatePricingMode(TruckSize $size): void
    {
        $mode = $size->quotation_pricing_mode;
        if (in_array($mode, ['distance', 'combined'], true) && $size->quotation_per_km_cents === null) {
            throw ValidationException::withMessages(['rates' => "Enter a price per kilometer for {$size->name}."]);
        }
        if (in_array($mode, ['weight', 'combined'], true) && $size->quotation_weight_tier === null) {
            throw ValidationException::withMessages(['rates' => "Enter the weight pricing for {$size->name}."]);
        }
        if ($mode === 'combined' && $size->quotation_distance_tier === null) {
            throw ValidationException::withMessages(['rates' => "Enter the included distance for {$size->name}."]);
        }
    }

    private function normalizeTiers(array $attributes): array
    {
        foreach (['quotation_distance_tier', 'quotation_weight_tier'] as $key) {
            if (isset($attributes[$key])) {
                $attributes[$key] = array_map('intval', $attributes[$key]);
            }
        }

        return $attributes;
    }

    public function route(Request $request, Tenant $tenant, RoadDistance $distance): JsonResponse
    {
        abort_if($tenant->company() === null, 403);

        return $this->measure($request, $distance);
    }

    public function portalRoute(Request $request, RoadDistance $distance): JsonResponse
    {
        $this->portalCompany();

        return $this->measure($request, $distance);
    }

    public function portalPdf(Request $request, Tenant $tenant, WebsiteQuoteDocument $document): Response
    {
        $estimate = $request->validate([
            'mode' => ['required', 'in:air,sea,land,truck'],
            'saved_id' => ['nullable', 'uuid'],
            'saved_at' => ['nullable', 'date_format:Y-m-d\TH:i:s.v\Z'],
            'customer' => ['nullable', 'string', 'max:240'],
            'contact' => ['nullable', 'string', 'max:240'],
            'service' => ['required', 'string', 'max:180'],
            'route' => ['required', 'string', 'max:1200'],
            'shipment' => ['required', 'string', 'max:240'],
            'truck_name' => ['nullable', 'string', 'max:240'],
            'truck_size_id' => ['nullable', 'ulid'],
            'provisional_rates' => ['sometimes', 'boolean'],
            'cargo' => ['nullable', 'string', 'max:500'],
            'pickup' => ['nullable', 'string', 'max:600'],
            'delivery' => ['nullable', 'string', 'max:600'],
            'valid_until' => ['nullable', 'date_format:Y-m-d'],
            'lead_time' => ['nullable', 'string', 'max:180'],
            'resolution' => ['nullable', 'string', 'max:3000'],
            'rate_source' => ['nullable', 'string', 'max:250'],
            'vat_source' => ['nullable', 'string', 'max:250'],
            'lines' => ['required', 'array', 'list', 'min:1', 'max:25'],
            'lines.*' => ['required', 'array:label,cents,basis,source'],
            'lines.*.label' => ['required', 'string', 'max:160'],
            'lines.*.cents' => ['required', 'integer', 'min:0', 'max:10000000000000'],
            'lines.*.basis' => ['nullable', 'string', 'max:500'],
            'lines.*.source' => ['nullable', 'string', 'max:500'],
            'vat_cents' => ['required', 'integer', 'min:0', 'max:10000000000000'],
            'notes' => ['present', 'array', 'list', 'max:20'],
            'notes.*' => ['string', 'max:750'],
            'dropoffs' => ['nullable', 'array', 'list', 'min:1', 'max:'.self::MAX_DROP_OFFS],
            'dropoffs.*' => ['required', 'string', 'max:600'],
            'route_metres' => ['nullable', 'integer', 'min:0', 'max:40000000'],
            'route_leg_metres' => ['nullable', 'array', 'list', 'min:1', 'max:'.self::MAX_DROP_OFFS],
            'route_leg_metres.*' => ['required', 'integer', 'min:0', 'max:40000000'],
            'route_source' => ['nullable', 'in:truck,driving'],
            'route_pricing' => ['nullable', 'array:basis,per_km_cents,included_metres'],
            'route_pricing.basis' => ['required_with:route_pricing', 'in:distance,weight,combined'],
            'route_pricing.per_km_cents' => ['required_if:route_pricing.basis,distance,combined', 'nullable', 'integer', 'between:1,99999999'],
            'route_pricing.included_metres' => ['required_if:route_pricing.basis,combined', 'nullable', 'integer', 'between:1,40000000'],
            'route_pins' => ['nullable', 'array', 'list', 'max:'.(self::MAX_DROP_OFFS + 1)],
            'route_pins.*' => ['required', 'array:lat,lng'],
            'route_pins.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'route_pins.*.lng' => ['required', 'numeric', 'between:-180,180'],
        ]);
        $reference = 'EST-'.strtoupper($estimate['saved_id'] ?? (string) Str::uuid());
        $pdf = $tenant->use($this->portalCompany(), fn () => $document->estimatePdf($reference, $estimate));

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$reference.'.pdf"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function portalCompany(): Company
    {
        return Company::query()->active()->where('code', config('cargo.quotations.company_code'))->firstOrFail();
    }

    private function portalSettingsCompany(Tenant $tenant): Company
    {
        $company = $tenant->company();
        abort_unless($company?->isActive() && $company->code === config('cargo.quotations.company_code'), 403);

        return $company;
    }

    private function measure(Request $request, RoadDistance $distance): JsonResponse
    {
        $data = $request->validate([
            'stops' => ['required', 'array', 'list', 'min:2', 'max:'.(self::MAX_DROP_OFFS + 1)],
            'stops.*' => ['required', 'array:lat,lng'],
            'stops.*.lat' => ['required', 'numeric', 'between:-90,90'],
            'stops.*.lng' => ['required', 'numeric', 'between:-180,180'],
        ]);

        $stops = array_map(static fn (array $stop): array => [
            'lat' => (float) $stop['lat'],
            'lng' => (float) $stop['lng'],
        ], $data['stops']);
        foreach ($stops as $index => $stop) {
            if ($index > 0 && $stop === $stops[$index - 1]) {
                throw ValidationException::withMessages(['stops' => 'Move consecutive stops to different map points.']);
            }
        }

        return $this->payload(['route' => $distance->orderedRoadRoute($stops)]);
    }
}
