<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Controllers;

use App\Domain\Marketing\Services\WebsiteQuoteDocument;
use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trip\Services\RoadDistance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
