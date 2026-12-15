<?php

declare(strict_types=1);

namespace App\Domain\Billing\Services;

use App\Domain\Pricing\DTO\QuoteBreakdown;
use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Pricing\Models\TruckCategory;
use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Pricing\Services\BracketResolver;
use App\Domain\Pricing\Services\FuelIndex;
use App\Domain\Pricing\Services\ZoneResolver;
use App\Domain\Tenancy\Support\RateBook;
use App\Domain\Trip\Models\Trip;

class PricingService
{
    public const UNPRICED = 'This run has no price yet — add a zone line on the Pricing card or enter a price.';

    public const STOCK_TRANSFER_SOURCE = 'stock_transfer';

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
        return $this->breakdownFor(
            distanceM: (int) $trip->distance_total_m,
            weightKg: (int) $trip->weight_kg,
            truckCategoryId: $trip->truck_category_id,
            truckSizeId: $trip->truck_size_id,
            zoneId: $trip->pricing_zone_id,
            pinned: (bool) $trip->zone_pinned,
            dieselCents: $dieselCents,
            tripType: $trip->trip_type,
        );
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

        $card = $bracket->priceFor($cardKm, $weightKg);
        $currentDiesel = $dieselCents === null ? $this->fuel->currentPrice() : null;
        $dieselCents ??= $currentDiesel?->price_per_litre_cents;
        $fuel = $this->fuel->surchargeFor($bracket, $card, $zone, $dieselCents);
        $step = (int) $bracket->diesel_step_cents;
        $cbm = $bracket->truck_size_id === null ? $this->scaledCbm($truckSizeId) : null;

        if ($cbm !== null) {
            $total = $this->scale($card + $fuel['cents'], $cbm, $cardCbm);
            $card = $this->scale($card, $cbm, $cardCbm);
            $fuel['cents'] = $total - $card;
            $step = $this->scale($step, $cbm, $cardCbm);
        }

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
            driverSalaryCents: $bracket->driver_salary_cents,
            helperSalaryCents: $bracket->helper_salary_cents,
            allowanceCents: $bracket->allowance_cents,
            dieselEffectiveOn: $currentDiesel?->effective_on?->toDateString(),
        );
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

    private function kilometres(int $distanceM): int
    {
        return (int) ceil(max(0, $distanceM) / 1000);
    }

    public function currency(): string
    {
        return $this->rates->currency();
    }
}
