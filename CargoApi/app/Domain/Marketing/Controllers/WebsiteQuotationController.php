<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Controllers;

use App\Domain\Billing\Services\PricingService;
use App\Domain\Billing\Services\TaxService;
use App\Domain\Marketing\Models\MarketingLead;
use App\Domain\Marketing\Services\MarketingLeadTracking;
use App\Domain\Marketing\Services\WebsiteQuoteDocument;
use App\Domain\Pricing\Models\TruckCategory;
use App\Domain\Pricing\Services\FreightChargeSchedule;
use App\Domain\Pricing\Services\RouteQuotationPricing;
use App\Domain\Pricing\Services\TruckingChargeTerms;
use App\Domain\Pricing\Services\ZoneResolver;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trip\Services\RoadDistance;
use App\Domain\Vehicle\Models\Vehicle;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class WebsiteQuotationController extends ApiController
{
    public function distance(Request $request, RoadDistance $roads): JsonResponse
    {
        return $this->forWebsite($request, function () use ($request, $roads): JsonResponse {
            $route = $request->validate([...$this->routeRules(), 'include_path' => ['sometimes', 'boolean']]);

            if (($route['include_path'] ?? false) && $route['origin'] != $route['destination']) {
                $result = $roads->route(...$this->coordinates($route['origin'], $route['destination']));
                if ($result['source'] === 'road' && $result['metres'] > 0) {
                    return $this->payload(['distance_m' => $result['metres'], 'path' => $result['path']]);
                }
            }

            return $this->payload([
                'distance_m' => $this->confirmedDistance($roads, $route['origin'], $route['destination']),
            ]);
        });
    }

    public function zone(Request $request, ZoneResolver $zones, PricingService $pricing): JsonResponse
    {
        return $this->forWebsite($request, function () use ($request, $zones, $pricing): JsonResponse {
            $input = $request->validate(['distance_m' => ['required', 'integer', 'between:1,6000000']]);
            $dryGoods = TruckCategory::query()->active()->where('key', 'dry-goods')->value('id');
            $km = $pricing->kilometres((int) $input['distance_m']);
            $zone = $dryGoods === null ? null : $zones->resolve(null, $km, truckCategoryId: $dryGoods);

            return $this->payload(['zone' => $zone === null ? null : [
                'name' => $zone->name,
                'band' => $zone->band(),
                'pricing_km' => $km,
            ]]);
        });
    }

    public function catalog(Request $request, RouteQuotationPricing $routes): JsonResponse
    {
        return $this->forWebsite($request, function () use ($request, $routes): JsonResponse {
            $request->validate(['pricing_basis' => ['sometimes', 'in:route,zone']]);
            $route = $request->input('pricing_basis') === 'route';
            $vehicles = $this->websiteFleet(route: $route)->get()
                ->map(fn (Vehicle $vehicle): array => $this->vehicleClass($vehicle) + ($route
                    ? ['rate_summary' => $routes->summary($vehicle->size)]
                    : []));

            return $this->payload(['vehicles' => $vehicles->sortBy($route ? 'capacity_cbm' : 'label')->values()->all()]);
        });
    }

    public function charges(Request $request, Tenant $tenant): JsonResponse
    {
        return $this->forWebsite($request, function () use ($request, $tenant): JsonResponse {
            $input = $request->validate([
                'mode' => ['required', 'in:air,land,sea,truck'],
                'pricing_basis' => ['sometimes', 'in:route,zone'],
                'truck_size_id' => ['sometimes', 'prohibited_unless:mode,truck', 'ulid'],
            ]);
            $company = $tenant->company();
            if ($input['mode'] !== 'truck') {
                return $this->payload(FreightChargeSchedule::forMode($input['mode'], $company));
            }

            // With automatic selection, show shared terms until the estimate identifies a truck.
            $sizes = collect();
            $id = $input['truck_size_id'] ?? null;
            if ($id !== null) {
                $vehicle = $this->websiteFleet(route: ($input['pricing_basis'] ?? 'route') === 'route')
                    ->where('truck_size_id', $id)->firstOrFail();
                $sizes->push($vehicle->size);
            }

            return $this->payload(TruckingChargeTerms::schedule($company, truckId: $id, sizes: $sizes));
        });
    }

    public function estimate(Request $request, PricingService $pricing, TaxService $tax, RouteQuotationPricing $routes): JsonResponse
    {
        return $this->forWebsite($request, function () use ($request, $pricing, $tax, $routes): JsonResponse {
            // The authenticated website calculates road distance on its server.
            $route = $request->input('pricing_basis') === 'route';
            $input = $request->validate([
                'pricing_basis' => ['sometimes', 'in:route,zone'],
                'distance_m' => ['required', 'integer', 'min:1', 'max:6000000'],
                'weight_kg' => $route
                    ? ['required', 'numeric', 'decimal:0,3', 'between:0.001,60000']
                    : ['required', 'integer', 'between:1,60000'],
                'volume_cbm' => ['sometimes', 'nullable', 'numeric', 'gt:0', 'max:200'],
                'intermediate_stops' => ['sometimes', 'array', 'list', 'max:9'],
                'intermediate_stops.*' => ['required', 'array:lat,lng'],
                'intermediate_stops.*.lat' => ['required', 'numeric', 'between:-90,90'],
                'intermediate_stops.*.lng' => ['required', 'numeric', 'between:-180,180'],
                ...$this->vehicleClassRules(),
                ...$this->routeRules(),
            ]);
            if (config('services.marketing.website_quotation_bounds')) {
                foreach ([$input['origin'], ...($input['intermediate_stops'] ?? []), $input['destination']] as $point) {
                    if (! $this->inCoverage($point)) {
                        return $this->payload(['option' => null, 'reason' => 'outside_coverage']);
                    }
                }
            }

            $dropCount = count($input['intermediate_stops'] ?? []) + 1;
            $result = $this->priceVehicleClasses($input, (int) $input['distance_m'], $pricing, $tax,
                preferDryGoods: true, dropCount: $dropCount, routes: $route ? $routes : null);
            $option = $result['options'][0] ?? null;
            if ($route && $option !== null) {
                $option['additional_charges'] = TruckingChargeTerms::schedule(app(Tenant::class)->company(), truckId: $option['truck_size_id']);
            }

            return $this->payload($option === null
                ? ['option' => null, 'reason' => $result['reason']]
                : ['option' => $option]);
        });
    }

    public function options(
        Request $request,
        RoadDistance $roads,
        PricingService $pricing,
        TaxService $tax,
    ): JsonResponse {
        return $this->forWebsite($request, function (string $company) use ($request, $roads, $pricing, $tax): JsonResponse {
            $this->quotationMailer();
            $input = $request->validate([
                'name' => ['required', 'string', 'min:2', 'max:120'],
                'company' => ['nullable', 'string', 'max:120'],
                'email' => ['required', 'email:rfc', 'max:254'],
                'phone' => ['required', 'string', 'max:40'],
                'service' => ['required', Rule::in(['Trucking', 'Freight Hauling', 'Inter-City & Provincial Delivery'])],
                'pickup' => ['nullable', 'string', 'max:240'],
                'dropoff' => ['nullable', 'string', 'max:240'],
                'cargo' => ['required', 'string', 'min:3', 'max:240'],
                'date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.now('Asia/Manila')->toDateString()],
                'utm_content' => ['nullable', 'string', 'max:100'],
                'weight_kg' => ['required', 'integer', 'between:1,60000'],
                'volume_cbm' => ['required', 'numeric', 'gt:0', 'max:200'],
                ...$this->vehicleClassRules(),
                ...$this->routeRules(),
            ]);
            $from = $input['origin'];
            $to = $input['destination'];
            if (! $this->inCoverage($from) || ! $this->inCoverage($to)) {
                return $this->payload(['options' => []]);
            }
            $metres = $this->confirmedDistance($roads, $from, $to);
            if ($metres === null) {
                return $this->payload(['options' => []]);
            }

            $result = $this->priceVehicleClasses($input, $metres, $pricing, $tax);
            $options = array_map(fn (array $option): array => ['id' => (string) Str::uuid(), ...$option], $result['options']);
            if ($options === []) {
                return $this->payload(['options' => []]);
            }

            $id = (string) Str::uuid();
            $expires = now()->addMinutes(15);
            Cache::put("website-quotation:{$company}:{$id}", [
                'input' => $input,
                'metres' => $metres,
                'options' => array_column($options, null, 'id'),
                'expires_at' => $expires->timestamp,
            ], $expires);

            return $this->payload([
                'id' => $id,
                'options' => $options,
                'distance_m' => $metres,
                'expires_at' => $expires->toIso8601String(),
            ]);
        });
    }

    private function vehicleClassRules(): array
    {
        return [
            'truck_category_id' => ['nullable', 'required_with:truck_size_id', 'string', 'max:64'],
            'truck_size_id' => ['nullable', 'required_with:truck_category_id', 'string', 'max:64'],
        ];
    }

    private function websiteFleet(int $weightKg = 1, float $volumeCbm = 0, bool $route = false): Builder
    {
        return Vehicle::query()
            ->whereIn('status', [StatusValue::Active->value, StatusValue::Available->value])
            ->where('capacity_kg', '>=', $weightKg)
            ->whereHas('truckCategory', fn ($query) => $query->active())
            ->whereHas('size', fn ($query) => $query->active()->where('cbm', '>=', $volumeCbm)
                ->when($route, fn ($query) => $query->hasQuotationRates()))
            ->with(['truckCategory:id,key,name', $route ? 'size' : 'size:id,name,cbm'])
            ->select('truck_category_id', 'truck_size_id')->distinct();
    }

    private function vehicleClass(Vehicle $vehicle): array
    {
        return [
            'truck_category_id' => $vehicle->truck_category_id,
            'truck_category_key' => $vehicle->truckCategory->key,
            'truck_size_id' => $vehicle->truck_size_id,
            'label' => $vehicle->truckCategory->name.' / '.$vehicle->size->name,
            'capacity_cbm' => $vehicle->size->cbm,
        ];
    }

    private function priceVehicleClasses(
        array $input,
        int $metres,
        PricingService $pricing,
        TaxService $tax,
        bool $preferDryGoods = false,
        int $dropCount = 1,
        ?RouteQuotationPricing $routes = null,
    ): array {
        $grams = (int) round((float) $input['weight_kg'] * 1000);
        $fleet = $this->websiteFleet((int) ceil($grams / 1000), (float) ($input['volume_cbm'] ?? 0), $routes !== null);
        if (! empty($input['truck_category_id']) && ! empty($input['truck_size_id'])) {
            $fleet->where('truck_category_id', $input['truck_category_id'])->where('truck_size_id', $input['truck_size_id']);
        }

        $additionalDrops = $dropCount - 1;
        $dropRate = app(Tenant::class)->company()?->quote_additional_drop_cents ?? 0;
        $dropCharge = $additionalDrops * $dropRate;
        $vehicles = $fleet->get();
        $options = [];
        $hasZone = false;
        foreach ($vehicles as $vehicle) {
            if ($routes !== null) {
                $options[] = $this->vehicleClass($vehicle) + $routes->estimate($vehicle->size, $metres, $grams);

                continue;
            }
            $rate = $pricing->breakdownFor(
                distanceM: $metres,
                weightKg: (int) $input['weight_kg'],
                truckCategoryId: $vehicle->truck_category_id,
                truckSizeId: $vehicle->truck_size_id,
                tripType: 'normal',
            );
            $hasZone = $hasZone || $rate->zoneId !== null;
            if ($rate->cents === null || $rate->cents <= 0 || $rate->cardCents === null) {
                continue;
            }
            $charges = $tax->on($rate->cents + $dropCharge);
            $options[] = [
                ...$this->vehicleClass($vehicle),
                'zone_name' => $rate->zoneName,
                'zone_band' => $rate->zoneBand,
                'pricing_km' => $rate->km,
                'currency' => $rate->currency,
                'freight_cents' => $rate->cardCents,
                'fuel_cents' => $rate->cents - $rate->cardCents,
                'additional_drop_count' => $additionalDrops,
                'additional_drop_cents' => $dropCharge,
                'net_cents' => $charges->net_cents,
                'vat_cents' => $charges->vat_cents,
                'total_cents' => $charges->grossCents(),
            ];
        }

        $order = fn (array $option): array => [
            $preferDryGoods && $option['truck_category_key'] !== 'dry-goods',
            $option['total_cents'],
            $option['label'],
        ];
        usort($options, fn (array $a, array $b): int => $order($a) <=> $order($b));

        return [
            'options' => $options,
            'reason' => match (true) {
                $options !== [] => null,
                $vehicles->isEmpty() => 'no_eligible_vehicle',
                $hasZone => 'no_rate',
                default => 'no_zone',
            },
        ];
    }

    public function email(Request $request, MarketingLeadTracking $tracking): JsonResponse
    {
        return $this->forWebsite($request, function (string $company) use ($request, $tracking): JsonResponse {
            $mailer = $this->quotationMailer();
            $data = $request->validate(['id' => ['required', 'uuid'], 'option' => ['required', 'uuid']]);
            $key = "website-quotation:{$company}:".$data['id'];

            return Cache::lock($key.':lock', 120)->get(function () use ($key, $data, $tracking, $mailer): JsonResponse {
                $ref = 'CRQ-'.strtoupper($data['id']);
                $sent = Cache::get($key.':sent');
                if ($sent !== null) {
                    abort_unless($sent === $data['option'], 409);

                    return $this->payload(['reference' => $ref]);
                }
                $quote = Cache::get($key);
                abort_unless($quote && $quote['expires_at'] > now()->timestamp, 410);
                $option = $quote['options'][$data['option']] ?? null;
                abort_unless($option !== null, 422);
                $selected = Cache::get($key.':selected');
                abort_if($selected !== null && $selected !== $data['option'], 409);
                $input = $quote['input'];
                $recipientLimit = 'website-quotation-recipient:'.hash('sha256', strtolower($input['email']));
                abort_if(RateLimiter::tooManyAttempts($recipientLimit, 3), 429);
                RateLimiter::hit($recipientLimit, 3600);

                $pdf = app(WebsiteQuoteDocument::class)->instantPdf($ref, now()->toIso8601String(), $input, $option, $quote['metres']);

                Cache::put($key.':selected', $data['option'], now()->addMinutes(15));
                $lead = $tracking->quote($ref, $input['utm_content'] ?? null, [
                    'website_form' => 'quote',
                    'contact_name' => $input['name'],
                    'email' => $input['email'],
                    'phone' => $input['phone'],
                    'quote_details' => [
                        'estimate_cents' => $option['total_cents'],
                        'fields' => array_filter([
                            'Company' => $input['company'] ?? null,
                            'Service' => $input['service'],
                            'Vehicle class' => $option['label'],
                            'Pickup' => $input['pickup'] ?? null,
                            'Pickup pin' => implode(', ', [$input['origin']['lat'], $input['origin']['lng']]),
                            'Delivery' => $input['dropoff'] ?? null,
                            'Delivery pin' => implode(', ', [$input['destination']['lat'], $input['destination']['lng']]),
                            'Road distance' => number_format($quote['metres'] / 1000, 1).' km',
                            'Cargo' => $input['cargo'],
                            'Weight (kg)' => (string) $input['weight_kg'],
                            'Volume (CBM)' => (string) $input['volume_cbm'],
                            'Preferred pickup date' => $input['date'] ?? null,
                        ]),
                        'instant' => ['shipment' => $input, 'option' => $option, 'distance_m' => $quote['metres']],
                    ],
                    'notes' => implode("\n", [
                        'Website quotation: '.$option['label'],
                        'Total: '.$option['currency'].' '.number_format($option['total_cents'] / 100, 2),
                        'Company: '.($input['company'] ?? ''),
                        'Pickup: '.($input['pickup'] ?? '').' ('.implode(', ', [$input['origin']['lat'], $input['origin']['lng']]).')',
                        'Delivery: '.($input['dropoff'] ?? '').' ('.implode(', ', [$input['destination']['lat'], $input['destination']['lng']]).')',
                        'Cargo: '.$input['cargo'].' | '.$input['weight_kg'].' kg | '.$input['volume_cbm'].' m³',
                        'Preferred pickup date: '.($input['date'] ?? ''),
                    ]),
                ]);
                $message = Mail::mailer($mailer)->raw(
                    "Your Cargorush Logistics quotation {$ref} is attached. Please reply to this email to arrange your shipment.",
                    fn (Message $message) => $message->to($input['email'])
                        ->subject("Cargorush Logistics quotation {$ref}")
                        ->attachData($pdf, "{$ref}.pdf", ['mime' => 'application/pdf']),
                );
                abort_if($message === null, 503);
                MarketingLead::query()->whereKey($lead->id)->whereNull('quote_delivery')->update([
                    'quote_delivery' => json_encode(['revision' => 0, 'at' => now()->toIso8601String()], JSON_THROW_ON_ERROR),
                ]);
                Cache::put($key.':sent', $data['option'], now()->addDay());
                Cache::forget($key);

                return $this->payload(['reference' => $ref]);
            }) ?: response()->json(['message' => 'Quotation delivery is already in progress.'], 409);
        });
    }

    private function forWebsite(Request $request, Closure $callback): JsonResponse
    {
        $token = (string) config('services.marketing.quote_webhook_token');
        abort_unless($token !== '' && hash_equals($token, (string) $request->bearerToken()), 403);
        $company = config('services.marketing.leads_company_id');
        abort_unless(is_string($company) && $company !== '', 503);

        $tenant = app(Tenant::class);

        return $tenant->use($company, function () use ($tenant, $company, $callback): JsonResponse {
            abort_unless($tenant->company()?->isActive(), 404);

            return $callback($company);
        });
    }

    private function quotationMailer(): string
    {
        return app(WebsiteQuoteDocument::class)->mailer();
    }

    private function routeRules(): array
    {
        return [
            'origin' => ['required', 'array:lat,lng'],
            'origin.lat' => ['required', 'numeric', 'between:-90,90'],
            'origin.lng' => ['required', 'numeric', 'between:-180,180'],
            'destination' => ['required', 'array:lat,lng'],
            'destination.lat' => ['required', 'numeric', 'between:-90,90'],
            'destination.lng' => ['required', 'numeric', 'between:-180,180'],
        ];
    }

    private function confirmedDistance(RoadDistance $roads, array $from, array $to): ?int
    {
        if ($from == $to) {
            return null;
        }
        $route = $roads->between(...$this->coordinates($from, $to));

        return $route['source'] === 'road' && $route['metres'] > 0 ? $route['metres'] : null;
    }

    /** @return array{float, float, float, float} */
    private function coordinates(array $from, array $to): array
    {
        return [(float) $from['lat'], (float) $from['lng'], (float) $to['lat'], (float) $to['lng']];
    }

    private function inCoverage(array $point): bool
    {
        $bounds = explode(',', (string) config('services.marketing.website_quotation_bounds'));
        if (count($bounds) !== 4 || count(array_filter($bounds, 'is_numeric')) !== 4) {
            return false;
        }
        [$south, $west, $north, $east] = array_map('floatval', $bounds);

        return $point['lat'] >= $south && $point['lat'] <= $north
            && $point['lng'] >= $west && $point['lng'] <= $east;
    }
}
