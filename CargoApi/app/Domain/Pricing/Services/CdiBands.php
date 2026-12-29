<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Services;

use App\Domain\Customer\Models\Customer;
use App\Domain\Pricing\Models\CustomerRate;
use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Pricing\Models\TruckCategory;
use App\Domain\Pricing\Models\TruckSize;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CdiBands
{
    public function copyDefault(Customer $customer, string $cardId): int
    {
        abort_unless($customer->isCdiCdo(), 404);

        return DB::transaction(function () use ($customer, $cardId): int {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            $card = $customer->rateCards()->findOrFail($cardId);
            if ($card->rates()->whereNotNull('zone_rate')->exists()) {
                throw ValidationException::withMessages(['card' => 'This card already has distance bands.']);
            }
            $rates = $customer->rates()->whereNull('rate_card_id')->bookable()
                ->whereNotNull('zone_rate->company_band')->lockForUpdate()->get();
            if ($rates->isEmpty()) {
                throw ValidationException::withMessages(['card' => 'Enable band editing on the default CDI card first.']);
            }
            foreach ($rates as $rate) {
                $customer->rates()->make($rate->only(['label', 'amount_cents', 'notes']))->forceFill([
                    'rate_card_id' => $card->id,
                    'zone_rate' => $rate->zone_rate,
                ])->saveOrFail();
            }

            return $rates->count();
        });
    }

    public function create(Customer $customer, ?string $cardId, array $data, array $band, array $prices, array $crew): CustomerRate
    {
        abort_unless($customer->isCdiCdo(), 404);

        return DB::transaction(function () use ($customer, $cardId, $data, $band, $prices, $crew): CustomerRate {
            $customer = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            if ($cardId !== null) {
                $customer->rateCards()->findOrFail($cardId);
            }
            $category = $band['truck_category_id'] ?? null;
            $size = $band['truck_size_id'] ?? null;
            if (($category && ! TruckCategory::query()->active()->whereKey($category)->exists())
                || ($size && ! TruckSize::query()->active()->whereKey($size)->exists())) {
                throw ValidationException::withMessages(['band' => 'Select an active truck class and size.']);
            }

            $code = Str::upper(trim($band['code']));
            $min = (int) $band['min_km'];
            // The form includes the last kilometre. PricingZone stores an exclusive upper bound.
            $max = isset($band['max_km']) ? (int) $band['max_km'] + 1 : null;
            $rates = $customer->rates()->where('rate_card_id', $cardId)->bookable()->whereNotNull('zone_rate')->get();
            $same = $rates->filter(fn ($rate) => Str::upper($rate->zone_rate['band']['code']) === $code);
            $rules = $same->first()?->zone_rate;
            if ($rules && (! isset($rules['company_band']) || $rules['band']['min_km'] !== $min || $rules['band']['max_km'] !== $max)) {
                throw ValidationException::withMessages(['band' => 'This band code already has a different distance range.']);
            }
            if ($same->contains(fn ($rate) => ($rate->zone_rate['truck_category_id'] ?? null) === $category
                && ($rate->zone_rate['bracket']['truck_size_id'] ?? null) === $size)) {
                throw ValidationException::withMessages(['band' => 'This band already has a rate for that truck class and size.']);
            }

            $zone = $rules['band'] ?? ['code' => $code, 'name' => "Zone {$code}", 'min_km' => $min, 'max_km' => $max];
            $prefix = $code.' · '.(new PricingZone($zone))->band().' · ';
            $data['label'] = $prefix.$data['label'];
            if (mb_strlen($data['label']) > 160) {
                throw ValidationException::withMessages(['label' => 'Shorten the rate name to leave room for the band code and distance.']);
            }
            $baseline = (int) $prices['diesel_baseline_cents'];
            unset($prices['diesel_baseline_cents']);
            $rate = $customer->rates()->make($data);
            $rate->forceFill(['rate_card_id' => $cardId, 'zone_rate' => [
                'band' => $zone,
                'transferred' => true,
                'truck_category_id' => $category,
                'diesel_baseline_cents' => $baseline,
                'company_band' => $rules['company_band'] ?? [
                    'id' => (string) Str::ulid(), 'position' => (int) $rates->max('zone_rate.company_band.position') + 1,
                    'truck_category_id' => null, 'truck_category_key' => null,
                ],
                'company_bracket' => [
                    'id' => (string) Str::ulid(), 'position' => $same->count(), 'truck_category_id' => $category,
                ],
                'bracket' => [
                    'min_km' => null, 'max_km' => null, 'truck_size_id' => $size, 'diesel_rate_formula' => null,
                    ...array_map('intval', $prices), ...$crew,
                ],
            ]])->saveOrFail();

            return $rate;
        });
    }
}
