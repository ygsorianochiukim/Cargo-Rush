<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Controllers;

use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trip\Services\RoadDistance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RouteQuotationController extends ApiController
{
    private const MAX_DROP_OFFS = 11;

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

    public function portalSettings(Tenant $tenant): JsonResponse
    {
        return $this->optionsFor($this->portalSettingsCompany($tenant), portal: false);
    }

    public function savePortalSettings(Request $request, Tenant $tenant): JsonResponse
    {
        $company = $this->portalSettingsCompany($tenant);
        $this->persistRates($request, $company);

        return $this->optionsFor($company, portal: false);
    }

    private function optionsFor(Company $company, bool $portal): JsonResponse
    {
        $sizes = TruckSize::acrossCompanies()->where('company_id', $company->id)->active()->smallestFirst();
        if ($portal) {
            $sizes->whereNotNull('quotation_per_km_cents');
        }

        return $this->payload([
            'origin' => ['place' => $company->name, 'lat' => $company->latitude, 'lng' => $company->longitude],
            'truck_sizes' => $sizes->get(['id', 'name', 'cbm', 'quotation_per_km_cents']),
            'max_drop_offs' => self::MAX_DROP_OFFS,
            'truck_routing_available' => (string) config('cargo.routing.ors_key') !== '',
            ...($portal ? [] : ['used_by_portal' => $company->isActive() && $company->code === config('cargo.quotations.company_code')]),
        ]);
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
        $data = $request->validate([
            'rates' => ['required', 'array', 'list', 'max:500'],
            'rates.*' => ['required', 'array:id,quotation_per_km_cents'],
            'rates.*.id' => ['required', 'ulid', 'distinct'],
            'rates.*.quotation_per_km_cents' => ['present', 'nullable', 'integer', 'between:1,99999999'],
        ]);

        DB::transaction(function () use ($data, $company): void {
            $ids = array_column($data['rates'], 'id');
            $sizes = TruckSize::query()->where('company_id', $company->id)->active()
                ->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            if ($sizes->count() !== count($ids)) {
                throw ValidationException::withMessages(['rates' => 'One or more truck sizes are unavailable. Reload the settings and try again.']);
            }

            foreach ($data['rates'] as $rate) {
                $sizes[$rate['id']]->forceFill(['quotation_per_km_cents' => $rate['quotation_per_km_cents']])->saveOrFail();
            }
        });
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
