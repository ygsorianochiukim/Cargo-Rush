<?php

declare(strict_types=1);

namespace App\Domain\Billing\Services;

use App\Domain\Customer\Models\Customer;
use App\Domain\Pricing\DTO\QuoteBreakdown;
use App\Domain\Pricing\Models\CustomerRate;
use App\Domain\Pricing\Models\PricingBracket;
use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Pricing\Models\TruckCategory;
use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Pricing\Services\BracketResolver;
use App\Domain\Pricing\Services\FuelIndex;
use App\Domain\Pricing\Services\ZoneResolver;
use App\Domain\Tenancy\Support\RateBook;
use App\Domain\Trip\Models\Trip;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class PricingService
{
    public const UNPRICED = 'This run has no price yet — add a zone line on the Pricing card or enter a price.';

    public const STOCK_TRANSFER_SOURCE = 'stock_transfer';

    public const CUSTOMER_RATE_SOURCE = 'customer_rate';

    private const STOCK_TRANSFER_UNPRICED = 'Select a 28 or 54 CBM truck or enter a custom price for this stock transfer.';

    public function __construct(
        private readonly ZoneResolver $zones,
        private readonly BracketResolver $brackets,
        private readonly FuelIndex $fuel,
        private readonly RateBook $rates,
    ) {}

    public function quote(Trip $trip): ?int
    {
        return $this->breakdown($trip)->cents;
    }

    public function breakdown(Trip $trip, ?int $dieselCents = null): QuoteBreakdown
    {
        if ($trip->pricing_source === self::CUSTOMER_RATE_SOURCE) {
            $fuelSurcharge = (int) $trip->fuel_surcharge_cents;

            return new QuoteBreakdown(
                cents: $trip->price_cents,
                cardCents: $trip->price_cents === null ? null : $trip->price_cents - $fuelSurcharge,
                km: $this->kilometres((int) $trip->distance_total_m),
                weightKg: (int) $trip->weight_kg,
                fuelAdjustmentBp: (int) $trip->fuel_adjustment_bp,
                currency: $trip->currency ?? $this->currency(),
                source: self::CUSTOMER_RATE_SOURCE,
                additionalZoneCents: (int) $trip->additional_zone_cents,
                dieselCents: $trip->diesel_price_cents,
                fuelSurchargeCents: $fuelSurcharge,
            );
        }

        $primary = $this->primaryBreakdown($trip, $dieselCents);

        return $this->includeAdditionalZone($trip, $primary, $dieselCents);
    }

    public function primaryBreakdown(Trip $trip, ?int $dieselCents = null): QuoteBreakdown
    {
        return $this->breakdownFor(
            distanceM: (int) $trip->distance_total_m,
            weightKg: (int) $trip->weight_kg,
            truckCategoryId: $trip->truck_category_id,
            truckSizeId: $trip->truck_size_id,
            zoneId: $trip->pricing_zone_id,
            pinned: (bool) $trip->zone_pinned,
            dieselCents: $dieselCents,
            tripType: $trip->trip_type,
            customerId: $trip->customer_id,
        );
    }

    public function additionalZone(Trip $trip, ?int $dieselCents = null): ?QuoteBreakdown
    {
        if ($trip->additional_zone_id === null) {
            return null;
        }
        if (blank($trip->notes)) {
            throw ValidationException::withMessages(['notes' => 'Add trip notes before selecting an additional zone.']);
        }

        $extra = $this->breakdownFor(
            distanceM: (int) $trip->distance_total_m,
            weightKg: (int) $trip->weight_kg,
            truckCategoryId: $trip->truck_category_id,
            truckSizeId: $trip->truck_size_id,
            zoneId: $trip->additional_zone_id,
            pinned: true,
            dieselCents: $dieselCents,
        );
        if (! $extra->zonePinned || ! $extra->priced()) {
            throw ValidationException::withMessages(['additional_zone_id' => 'Choose an active additional zone with a rate for this truck and load.']);
        }

        return $extra;
    }

    public function includeAdditionalZone(Trip $trip, QuoteBreakdown $primary, ?int $dieselCents = null): QuoteBreakdown
    {
        $extra = $this->additionalZone($trip, $dieselCents);
        if ($extra === null) {
            return $primary;
        }
        if (! $primary->priced()) {
            throw ValidationException::withMessages(['additional_zone_id' => 'Set a base trip price before adding a zone charge.']);
        }
        if ($extra->zoneId === $primary->zoneId && strtoupper(trim((string) $extra->zoneCode)) !== 'D') {
            throw ValidationException::withMessages(['additional_zone_id' => 'Only Zone D can be selected twice.']);
        }

        return $primary->withAdditionalZone($extra);
    }

    public function breakdownFor(
        int $distanceM,
        int $weightKg,
        ?string $truckCategoryId = null,
        ?string $truckSizeId = null,
        ?string $zoneId = null,
        bool $pinned = false,
        ?int $dieselCents = null,
        ?string $tripType = null,
        ?string $customerId = null,
    ): QuoteBreakdown {
        $km = $this->kilometres($distanceM);
        $weightKg = max(0, $weightKg);

        if ($tripType === 'stock_transfer') {
            $cbm = $truckSizeId === null ? 28 : TruckSize::query()->whereKey($truckSizeId)->value('cbm');
            $cents = match ($cbm) {
                28 => 300_000,
                54 => 500_000,
                default => null,
            };

            return new QuoteBreakdown(
                cents: $cents,
                cardCents: $cents,
                km: $km,
                weightKg: $weightKg,
                fuelAdjustmentBp: 0,
                currency: $this->currency(),
                source: self::STOCK_TRANSFER_SOURCE,
                reason: $cents === null ? self::STOCK_TRANSFER_UNPRICED : null,
            );
        }

        $zone = $this->zones->resolve($zoneId, $km, $pinned, $truckCategoryId);
        $pinned = $pinned && $zone !== null && $zone->id === $zoneId;
        $cardKm = $pinned ? $zone->clamp($km) : $km;

        if ($zone === null) {
            return QuoteBreakdown::unzoned(
                km: $km,
                weightKg: $weightKg,
                currency: $this->currency(),
                reason: $this->noZoneReason($km, $truckCategoryId),
            );
        }

        $cardCbm = $this->cardCbm();
        $candidates = $this->brackets->candidatesFor($zone);
        $rateSizeId = $truckSizeId;
        if ($rateSizeId === null && $candidates->contains(fn ($line): bool => $line->truck_size_id !== null)) {
            $rateSizeId = TruckSize::query()->active()->where('cbm', $cardCbm)->orderBy('id')->value('id');
        }

        $bracket = $this->brackets->pick(
            $candidates,
            $cardKm,
            $truckCategoryId,
            $rateSizeId,
        );

        $ambiguousSize = false;
        if ($bracket === null && $truckCategoryId === null && $truckSizeId !== null) {
            $sizeRates = $candidates->filter(fn ($line): bool => $line->truck_size_id === $truckSizeId
                && $line->appliesTo($cardKm, $line->truck_category_id, $truckSizeId));
            if ($sizeRates->count() === 1) {
                $bracket = $sizeRates->first();
            }
            $ambiguousSize = $sizeRates->count() > 1;
        }

        if ($bracket === null) {
            return QuoteBreakdown::unzoned(
                km: $km,
                weightKg: $weightKg,
                currency: $this->currency(),
                reason: $this->noLineReason($zone, $truckCategoryId, $truckSizeId, $ambiguousSize),
                zoneId: $zone->id,
                zoneName: $zone->name,
                zoneCode: $zone->code,
                zoneBand: $zone->band(),
                zoneAlternatives: $this->alternatives($km, $zone, $truckCategoryId),
                zonePinned: $pinned,
            );
        }

        [$card, $fuel, $step, $cbm, $dieselCents, $dieselDate] = $this->linePrice(
            $bracket, $zone, $cardKm, $weightKg, $truckSizeId, $dieselCents,
        );
        $crewApplies = $customerId === null || ! config('cargo.customer_pricing_enabled') || $this->crewRatesApplyToCustomer($bracket, $customerId);

        return new QuoteBreakdown(
            cents: max(0, $card + $fuel['cents']),
            cardCents: $card,
            km: $km,
            weightKg: $weightKg,
            fuelAdjustmentBp: $fuel['bp'],
            currency: $this->currency(),
            source: 'zone',
            zoneId: $zone->id,
            zoneName: $zone->name,
            zoneCode: $zone->code,
            zoneBand: $zone->band(),
            bracketId: $bracket->id,
            bracketLabel: $bracket->label,
            bracketRange: $bracket->range(),
            dieselCents: $dieselCents,
            dieselBaselineCents: $this->fuel->baselineFor($zone),
            dieselStepCents: $step,
            dieselPesoSteps: $fuel['peso_steps'],
            fuelSurchargeCents: $fuel['stepped'] ? $fuel['cents'] : 0,
            fuelRule: $fuel['rule'],
            zoneAlternatives: $this->alternatives($km, $zone, $truckCategoryId),
            cbm: $cbm,
            cardCbm: $cbm === null ? null : $cardCbm,
            zonePinned: $pinned,
            driverSalaryCents: $crewApplies ? $bracket->driver_salary_cents : null,
            helperSalaryCents: $crewApplies ? $bracket->helper_salary_cents : null,
            allowanceCents: $crewApplies ? $bracket->allowance_cents : null,
            dieselEffectiveOn: $dieselDate,
        );
    }

    private function crewRatesApplyToCustomer(PricingBracket $bracket, string $customerId): bool
    {
        $linkedCustomers = CustomerRate::query()->bookable()->where('source_bracket_id', $bracket->id)
            ->distinct()->pluck('customer_id');

        return $linkedCustomers->isEmpty() || $linkedCustomers->containsStrict($customerId);
    }

    /** @return array{?CustomerRate, ?string} */
    public function matchCustomerRate(string $customerId, int $distanceM, ?string $truckCategoryId, ?string $truckSizeId): array
    {
        $rates = CustomerRate::query()->bookable()->whereNull('rate_card_id')->where('customer_id', $customerId)->get();
        if ($rates->isEmpty()) {
            return [null, null];
        }

        // Published copies are selectable while the customer's own card keeps automatic priority.
        $originalRates = $rates->whereNull('copied_from_rate_id');
        if ($originalRates->isNotEmpty()) {
            $rates = $originalRates;
        }

        $zoned = $rates->filter(fn (CustomerRate $rate): bool => $rate->zone_rate !== null);
        if ($zoned->isEmpty()) {
            if ($rates->count() === 1) {
                return [$rates->first(), null];
            }

            return [null, $rates->contains(fn (CustomerRate $rate): bool => $rate->route_fuel !== null)
                ? 'Choose the destination and truck rate for this trip.'
                : 'This card has multiple fixed rates. Choose a rate for this trip.'];
        }

        if ($distanceM <= 0) {
            return [null, 'Choose a pricing zone or enter the trip distance for automatic pricing.'];
        }

        $km = $this->kilometres($distanceM);
        $companyBands = $zoned->filter(fn (CustomerRate $rate): bool => isset($rate->zone_rate['company_band']));
        if ($companyBands->isNotEmpty()) {
            $rate = $this->matchCompanyBandSnapshot($companyBands, $km, $truckCategoryId, $truckSizeId);

            return [$rate, $rate === null ? "No customer rate covers {$km} km for the selected truck class and size." : null];
        }

        $matches = [];
        foreach ($zoned as $rate) {
            [$zone, $bracket] = $this->customerRateLine($rate);
            $bracket->truck_category_id = $rate->zone_rate['truck_category_id'];
            if ($zone->covers($km) && $bracket->appliesTo($km, $truckCategoryId, $truckSizeId)) {
                $matches[$bracket->specificity()][] = $rate;
            }
        }

        if ($matches === []) {
            return [null, "No customer rate covers {$km} km for the selected truck class and size."];
        }

        $best = $matches[max(array_keys($matches))];

        return count($best) === 1
            ? [$best[0], null]
            : [null, 'Multiple customer rates match this trip. Choose the rate to apply.'];
    }

    /** @param Collection<int, CustomerRate> $rates */
    private function matchCompanyBandSnapshot(Collection $rates, int $km, ?string $categoryId, ?string $sizeId): ?CustomerRate
    {
        $bands = $rates->groupBy('zone_rate.company_band.id');
        $specific = $categoryId === null ? collect() : $bands->filter(
            fn (Collection $band): bool => $band->first()->zone_rate['company_band']['truck_category_id'] === $categoryId,
        );
        $general = $bands->filter(fn (Collection $band): bool => $band->first()->zone_rate['company_band']['truck_category_id'] === null);
        $eligible = $specific->isNotEmpty() ? $specific : $general;
        if ($eligible->isEmpty()) {
            $eligible = $bands->filter(fn (Collection $band): bool => $band->first()->zone_rate['company_band']['truck_category_key'] === 'dry-goods'
                && ($categoryId === null || $band->contains(fn (CustomerRate $rate): bool => $rate->zone_rate['company_bracket']['truck_category_id'] === $categoryId)));
        }

        $selected = $eligible->sortBy(fn (Collection $band): array => [
            $band->first()->zone_rate['company_band']['position'],
            $band->first()->zone_rate['band']['min_km'],
            $band->first()->zone_rate['band']['code'],
        ])->first(fn (Collection $band): bool => (new PricingZone($band->first()->zone_rate['band']))->covers($km));
        if ($selected === null) {
            return null;
        }

        $brackets = $selected->map(function (CustomerRate $rate): PricingBracket {
            [, $bracket] = $this->customerRateLine($rate);

            return $bracket->forceFill($rate->zone_rate['company_bracket']);
        });
        $rateSizeId = $sizeId;
        if ($rateSizeId === null && $brackets->contains(fn (PricingBracket $bracket): bool => $bracket->truck_size_id !== null)) {
            $rateSizeId = TruckSize::query()->active()->where('cbm', $this->cardCbm())->orderBy('id')->value('id');
        }
        $bracket = $this->brackets->pick($brackets, $km, $categoryId, $rateSizeId);
        if ($bracket === null && $categoryId === null && $sizeId !== null) {
            $sizeRates = $brackets->filter(fn (PricingBracket $line): bool => $line->truck_size_id === $sizeId
                && $line->appliesTo($km, $line->truck_category_id, $sizeId));
            $bracket = $sizeRates->count() === 1 ? $sizeRates->first() : null;
        }

        return $bracket === null ? null : $selected->firstWhere('zone_rate.company_bracket.id', $bracket->id);
    }

    public function breakdownForCustomerRate(
        CustomerRate $rate,
        int $distanceM,
        int $weightKg,
        ?string $truckCategoryId,
        ?string $truckSizeId,
    ): QuoteBreakdown {
        $km = $this->kilometres($distanceM);
        $weightKg = max(0, $weightKg);
        $rules = $rate->zone_rate;
        if ($rules === null) {
            $diesel = null;
            $dieselCents = null;
            $applyFuel = false;
            if ($rate->route_fuel !== null) {
                [$fixedDiesel, $applyFuel] = $this->customerFuel($rate->customer);
                $diesel = $applyFuel && $fixedDiesel === null ? $this->fuel->currentPrice() : null;
                $dieselCents = $applyFuel ? $fixedDiesel ?? $diesel?->price_per_litre_cents : null;
            }
            $surcharge = $this->routeFuelSurcharge($rate, $dieselCents);
            $crewDistanceM = $distanceM > 0 ? $distanceM : intdiv($rate->route_fuel['round_trip_m'] ?? 0, 2);

            return new QuoteBreakdown(
                ...$this->customerCrewDefaults($rate, $crewDistanceM, $truckCategoryId, $truckSizeId),
                cents: $rate->amount_cents + $surcharge,
                cardCents: $rate->amount_cents,
                km: $km,
                weightKg: $weightKg,
                fuelAdjustmentBp: 0,
                currency: $this->currency(),
                source: self::CUSTOMER_RATE_SOURCE,
                dieselCents: $dieselCents,
                dieselBaselineCents: $applyFuel ? $rate->route_fuel['baseline_cents'] : null,
                fuelSurchargeCents: $surcharge,
                fuelRule: $dieselCents === null ? 'none' : 'route',
                dieselEffectiveOn: $diesel?->effective_on?->toDateString(),
            );
        }

        [$zone, $bracket] = $this->customerRateLine($rate);
        $pricingKm = $km > 0 ? $km : max((int) $zone->min_km, (int) $bracket->min_km);
        if (! $zone->covers($pricingKm) || ! $bracket->covers($pricingKm)) {
            return QuoteBreakdown::unzoned($km, $weightKg, $this->currency(), "The selected customer rate does not cover {$km} km.");
        }

        if (($rules['truck_category_id'] !== null && $truckCategoryId !== null && $rules['truck_category_id'] !== $truckCategoryId)
            || ($bracket->truck_size_id !== null && $truckSizeId !== null && $bracket->truck_size_id !== $truckSizeId)) {
            return QuoteBreakdown::unzoned($km, $weightKg, $this->currency(), 'Choose a customer rate for the selected truck class and size.');
        }

        [$fixedDiesel, $applyFuel] = $this->customerFuel($rate->customer);
        [$card, $fuel, $step, $cbm, $dieselCents, $dieselDate] = $this->linePrice(
            $bracket, $zone, $pricingKm, $weightKg, $truckSizeId, $fixedDiesel, $applyFuel,
        );

        return new QuoteBreakdown(
            ...$this->customerCrewDefaults($rate, $distanceM > 0 ? $distanceM : $pricingKm * 1000, $truckCategoryId, $truckSizeId),
            cents: max(0, $card + $fuel['cents']),
            cardCents: $card,
            km: $km,
            weightKg: $weightKg,
            fuelAdjustmentBp: $fuel['bp'],
            currency: $this->currency(),
            source: self::CUSTOMER_RATE_SOURCE,
            dieselCents: $dieselCents,
            dieselBaselineCents: $applyFuel ? $this->fuel->baselineFor($zone) : null,
            dieselStepCents: $step,
            dieselPesoSteps: $fuel['peso_steps'],
            fuelSurchargeCents: $fuel['stepped'] ? $fuel['cents'] : 0,
            fuelRule: $fuel['rule'],
            cbm: $cbm,
            cardCbm: $cbm === null ? null : $this->cardCbm(),
            dieselEffectiveOn: $dieselDate,
        );
    }

    /** @return array{driverSalaryCents: ?int, helperSalaryCents: ?int, allowanceCents: ?int} */
    private function customerCrewDefaults(
        CustomerRate $rate,
        int $distanceM,
        ?string $truckCategoryId,
        ?string $truckSizeId,
    ): array {
        [
            'driver_salary_cents' => $driver,
            'helper_salary_cents' => $helper,
            'allowance_cents' => $allowance,
        ] = $rate->cardCrewRates();

        $company = ! $rate->isTransferredBand() && ($driver === null || $helper === null || $allowance === null)
            ? $this->breakdownFor($distanceM, 0, $truckCategoryId, $truckSizeId, customerId: $rate->customer_id)
            : null;

        return [
            'driverSalaryCents' => $driver ?? $company?->driverSalaryCents,
            'helperSalaryCents' => $helper ?? $company?->helperSalaryCents,
            'allowanceCents' => $allowance ?? $company?->allowanceCents,
        ];
    }

    /**
     * @param  Collection<int, CustomerRate>  $rates
     * @return array{price_per_litre_cents: ?int, adjusted_base_cents: array<string, int>}|null
     */
    public function customerRateFuelPreview(Customer $customer, Collection $rates): ?array
    {
        $fuelRates = $rates->filter(static fn (CustomerRate $rate): bool => $rate->zone_rate !== null || $rate->route_fuel !== null);
        if ($fuelRates->isEmpty()) {
            return null;
        }

        [$fixedDiesel, $applyFuel] = $this->customerFuel($customer);
        $dieselCents = $applyFuel ? ($fixedDiesel ?? $this->fuel->currentPriceCents()) : null;
        $amounts = [];
        foreach ($fuelRates as $rate) {
            if ($rate->zone_rate === null) {
                $amounts[$rate->id] = $rate->amount_cents + $this->routeFuelSurcharge($rate, $dieselCents);

                continue;
            }

            [$zone, $bracket] = $this->customerRateLine($rate);
            $base = $rate->amount_cents;
            $fuel = $this->fuel->surchargeFor($bracket, $base, $zone, $dieselCents);
            $amounts[$rate->id] = $base + $fuel['cents'];
        }

        return ['price_per_litre_cents' => $dieselCents, 'adjusted_base_cents' => $amounts];
    }

    public function customerZoneFuelQuote(Trip $trip, int $dieselCents): ?QuoteBreakdown
    {
        $rate = $trip->customerRate;
        if ($rate?->zone_rate === null || $rate->customer_id !== $trip->customer_id
            || $trip->customer?->rateFuelPreference()['mode'] !== 'live') {
            return null;
        }

        [$zone, $bracket] = $this->customerRateLine($rate);
        $km = $this->kilometres((int) $trip->distance_total_m);
        $weight = (int) $trip->weight_kg;
        $extra = (int) $trip->additional_zone_cents;
        $pricingKm = $km ?: max((int) $zone->min_km, (int) $bracket->min_km);
        [, $previousFuel] = $this->linePrice($bracket, $zone, $pricingKm, $weight, $trip->truck_size_id,
            $trip->diesel_price_cents, $trip->diesel_price_cents !== null);
        [, $fuel] = $this->linePrice($bracket, $zone, $pricingKm, $weight, $trip->truck_size_id, $dieselCents);
        // Apply only the fuel difference to the booked price, including for capacity-scaled rates.
        $base = $trip->price_cents - $extra - $previousFuel['cents'];

        return new QuoteBreakdown(
            cents: max(0, $base + $fuel['cents']) + $extra,
            cardCents: $base,
            km: $km,
            weightKg: $weight,
            fuelAdjustmentBp: $fuel['bp'],
            currency: $trip->currency ?? $this->currency(),
            source: self::CUSTOMER_RATE_SOURCE,
            dieselCents: $dieselCents,
            fuelSurchargeCents: $fuel['stepped'] ? $fuel['cents'] : 0,
            additionalZoneCents: $extra,
        );
    }

    private function routeFuelSurcharge(CustomerRate $rate, ?int $dieselCents): int
    {
        $rules = $rate->route_fuel;
        if ($rules === null || $dieselCents === null || $dieselCents <= $rules['baseline_cents']) {
            return 0;
        }

        $litres = $rules['round_trip_m'] / 1000 / $rules['km_per_litre'];
        $sourceBaseCents = (float) $rules['source_base_pesos'] * 100;
        // Use the workbook precision until the total is rounded, unless the base has been edited.
        $base = (int) round($sourceBaseCents) === $rate->amount_cents ? $sourceBaseCents : $rate->amount_cents;

        return (int) round($base + ($dieselCents - $rules['baseline_cents']) * $litres) - $rate->amount_cents;
    }

    /** @return array{PricingZone, PricingBracket} */
    private function customerRateLine(CustomerRate $rate): array
    {
        $rules = $rate->zone_rate;
        $zone = new PricingZone([...$rules['band'], 'diesel_baseline_cents' => $rules['diesel_baseline_cents']]);
        $bracket = new PricingBracket([...$rules['bracket'], 'base_cents' => $rate->amount_cents]);

        return [$zone, $bracket->setRelation('zone', $zone)];
    }

    /** @return array{?int, bool} */
    private function customerFuel(?Customer $customer): array
    {
        $preference = $customer?->rateFuelPreference();

        return [$preference['price_per_litre_cents'] ?? null, ($preference['mode'] ?? 'live') !== 'none'];
    }

    private function linePrice(
        PricingBracket $bracket,
        PricingZone $zone,
        int $km,
        int $weightKg,
        ?string $truckSizeId,
        ?int $dieselCents,
        bool $applyFuel = true,
    ): array {
        $card = $bracket->priceFor($km, $weightKg);
        $currentDiesel = $applyFuel && $dieselCents === null ? $this->fuel->currentPrice() : null;
        $dieselCents = $applyFuel ? $dieselCents ?? $currentDiesel?->price_per_litre_cents : null;
        $fuel = $this->fuel->surchargeFor($bracket, $card, $zone, $dieselCents);
        $step = $applyFuel ? (int) $bracket->diesel_step_cents : 0;
        $cbm = $bracket->truck_size_id === null ? $this->scaledCbm($truckSizeId) : null;

        if ($cbm !== null) {
            $cardCbm = $this->cardCbm();
            $total = $this->scale($card + $fuel['cents'], $cbm, $cardCbm);
            $card = $this->scale($card, $cbm, $cardCbm);
            $fuel['cents'] = $total - $card;
            $step = $this->scale($step, $cbm, $cardCbm);
        }

        return [$card, $fuel, $step, $cbm, $dieselCents, $currentDiesel?->effective_on?->toDateString()];
    }

    private function scaledCbm(?string $truckSizeId): ?int
    {
        if ($truckSizeId === null) {
            return null;
        }

        $cbm = TruckSize::query()->whereKey($truckSizeId)->value('cbm');

        return $cbm === null || (int) $cbm === $this->cardCbm() ? null : (int) $cbm;
    }

    public function cardCbm(): int
    {
        return max(1, (int) config('cargo.card_cbm', 28));
    }

    private function scale(int $cents, int $cbm, int $cardCbm): int
    {
        return (int) round($cents * $cbm / $cardCbm);
    }

    public static function mustBePriced(Trip $trip): void
    {
        abort_if($trip->price_cents === null, 422, $trip->trip_type === 'stock_transfer' ? self::STOCK_TRANSFER_UNPRICED : self::UNPRICED);
    }

    private function noZoneReason(int $km, ?string $truckCategoryId): string
    {
        if (! PricingZone::query()->active()->exists()) {
            return 'There are no zones on the Pricing card yet, so nothing prices this run.';
        }

        return "No zone covers {$km} km".$this->forClass($truckCategoryId).'.';
    }

    private function noLineReason(PricingZone $zone, ?string $truckCategoryId, ?string $truckSizeId, bool $ambiguousSize): string
    {
        $line = $truckCategoryId === null
            ? ' has no rate line'
            : ' has no line'.$this->forClass($truckCategoryId);

        $cbm = $truckSizeId === null ? null : TruckSize::query()->whereKey($truckSizeId)->value('cbm');
        $size = $cbm === null ? '' : " at {$cbm} CBM";

        if ($ambiguousSize) {
            return "Zone {$zone->code} ({$zone->band()}) has multiple rates{$size}. Set the truck class in Vehicle Management.";
        }

        return "Zone {$zone->code} ({$zone->band()}){$line}{$size}.";
    }

    private function forClass(?string $truckCategoryId): string
    {
        $name = $truckCategoryId === null
            ? null
            : TruckCategory::query()->whereKey($truckCategoryId)->value('name');

        return $name === null ? '' : " for a {$name}";
    }

    /** @return array<int, array{id: string, code: string, name: string, band: string}> */
    private function alternatives(int $km, ?PricingZone $priced, ?string $truckCategoryId): array
    {
        return $this->zones->covering($km, $truckCategoryId)
            ->reject(fn (PricingZone $zone): bool => $zone->id === $priced?->id)
            ->map(fn (PricingZone $zone): array => [
                'id' => $zone->id,
                'code' => $zone->code,
                'name' => $zone->name,
                'band' => $zone->band(),
            ])
            ->values()
            ->all();
    }

    public function kilometres(int $distanceM): int
    {
        return (int) ceil(max(0, $distanceM) / 1000);
    }

    public function currency(): string
    {
        return $this->rates->currency();
    }
}
