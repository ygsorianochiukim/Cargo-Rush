<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Controllers;

use App\Domain\Billing\Services\PricingService;
use App\Domain\Billing\Services\TaxService;
use App\Domain\Marketing\Services\MarketingLeadTracking;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trip\Services\RoadDistance;
use App\Domain\Vehicle\Models\Vehicle;
use Barryvdh\DomPDF\Facade\Pdf;
use Closure;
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
            $route = $request->validate($this->routeRules());

            return $this->payload([
                'distance_m' => $this->confirmedDistance($roads, $route['origin'], $route['destination']),
            ]);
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
                'service' => ['required', Rule::in(['Freight Hauling', 'Inter-City & Provincial Delivery'])],
                'pickup' => ['nullable', 'string', 'max:240'],
                'dropoff' => ['nullable', 'string', 'max:240'],
                'cargo' => ['required', 'string', 'min:3', 'max:240'],
                'date' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.now('Asia/Manila')->toDateString()],
                'utm_content' => ['nullable', 'string', 'max:100'],
                'weight_kg' => ['required', 'integer', 'between:1,60000'],
                'volume_cbm' => ['required', 'numeric', 'gt:0', 'max:200'],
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

            $vehicles = Vehicle::query()
                ->whereIn('status', [StatusValue::Active->value, StatusValue::Available->value])
                ->where('capacity_kg', '>=', $input['weight_kg'])
                ->whereHas('truckCategory', fn ($query) => $query->active())
                ->whereHas('size', fn ($query) => $query->active()->where('cbm', '>=', $input['volume_cbm']))
                ->with(['truckCategory:id,name', 'size:id,name,cbm'])
                ->select('truck_category_id', 'truck_size_id')->distinct()->get();

            $options = [];
            foreach ($vehicles as $vehicle) {
                $rate = $pricing->breakdownFor(
                    distanceM: $metres,
                    weightKg: (int) $input['weight_kg'],
                    truckCategoryId: $vehicle->truck_category_id,
                    truckSizeId: $vehicle->truck_size_id,
                    tripType: 'normal',
                );
                if ($rate->cents === null || $rate->cents <= 0 || $rate->cardCents === null) {
                    continue;
                }
                $charges = $tax->on($rate->cents);
                $options[] = [
                    'id' => (string) Str::uuid(),
                    'label' => $vehicle->truckCategory->name.' / '.$vehicle->size->name,
                    'capacity_cbm' => $vehicle->size->cbm,
                    'currency' => $rate->currency,
                    'freight_cents' => $rate->cardCents,
                    'fuel_cents' => $rate->cents - $rate->cardCents,
                    'net_cents' => $charges->net_cents,
                    'vat_cents' => $charges->vat_cents,
                    'total_cents' => $charges->grossCents(),
                ];
            }
            if ($options === []) {
                return $this->payload(['options' => []]);
            }

            usort($options, fn ($a, $b) => [$a['total_cents'], $a['label']] <=> [$b['total_cents'], $b['label']]);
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

                $issued = now('Asia/Manila')->format('d M Y');
                $pdf = Pdf::loadView('marketing.website-quotation', [
                    'reference' => $ref,
                    'issued' => $issued,
                    'shipment' => $input,
                    'option' => $option,
                    'distance' => number_format($quote['metres'] / 1000, 1),
                ])->setPaper('a4')->output();

                Cache::put($key.':selected', $data['option'], now()->addMinutes(15));
                $tracking->quote($ref, $input['utm_content'] ?? null, [
                    'website_form' => 'quote',
                    'contact_name' => $input['name'],
                    'email' => $input['email'],
                    'phone' => $input['phone'],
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
        $mailer = config('services.marketing.website_quotation_mailer');
        $transport = is_string($mailer) ? config("mail.mailers.{$mailer}.transport") : null;
        abort_unless(in_array($transport, ['smtp', 'ses', 'postmark', 'resend'], true), 503);

        return $mailer;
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
        $route = $roads->between((float) $from['lat'], (float) $from['lng'], (float) $to['lat'], (float) $to['lng']);

        return $route['source'] === 'road' && $route['metres'] > 0 ? $route['metres'] : null;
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
