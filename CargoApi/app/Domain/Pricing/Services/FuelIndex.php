<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Services;

use App\Domain\Pricing\Models\DieselPrice;
use App\Domain\Pricing\Models\PricingBracket;
use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Pricing\Repositories\DieselPriceRepository;

class FuelIndex
{
    public function __construct(private readonly DieselPriceRepository $prices) {}

    /** @return array{cents: int, bp: int, stepped: bool, peso_steps: int, rule: string} */
    public function surchargeFor(PricingBracket $bracket, int $cardCents, ?PricingZone $zone, ?int $current): array
    {
        $baseline = $this->baselineFor($zone);
        if ($bracket->hasDieselStep()) {
            $steps = $current === null ? 0 : intdiv($current - $baseline, 100);
            $adjustment = $bracket->diesel_step_cents * $steps;
            $formula = $bracket->diesel_rate_formula;
            $wholePesoPrice = intdiv($baseline, 100) + $steps;

            if ($formula !== null && $baseline === $formula['first_peso'] * 100
                && $wholePesoPrice >= $formula['first_peso'] && $wholePesoPrice <= $formula['last_peso']
                && $bracket->diesel_step_cents === (int) round($formula['step_pesos'] * 100)
                && $cardCents === $this->formulaRate($formula, $formula['first_peso'])) {
                $adjustment = $this->formulaRate($formula, $wholePesoPrice) - $cardCents;
            }

            return [
                'cents' => max(-$cardCents, $adjustment),
                'bp' => 0,
                'stepped' => true,
                'peso_steps' => $steps,
                'rule' => $current === null ? 'none' : 'step',
            ];
        }

        $bp = $current === null ? 0 : $this->adjustmentBp($zone, $current);

        return [
            'cents' => $this->apply($cardCents, $bp) - $cardCents,
            'bp' => $bp,
            'stepped' => false,
            'peso_steps' => 0,
            'rule' => $current === null ? 'none' : 'percentage',
        ];
    }

    private function formulaRate(array $formula, int $dieselPesos): int
    {
        return (int) round($formula['base_pesos'] + ($dieselPesos - $formula['reference_peso']) * $formula['step_pesos']) * 100;
    }

    public function adjustmentBp(?PricingZone $zone = null, ?int $dieselCents = null): int
    {
        $current = $dieselCents ?? $this->currentPriceCents();

        if ($current === null) {
            return 0;
        }

        $baseline = $this->baselineFor($zone);

        if ($baseline <= 0) {
            return 0;
        }

        $moveBp = (int) round((($current - $baseline) / $baseline) * 10_000);
        $sensitivity = (float) config('cargo.diesel.sensitivity');
        $cap = abs((int) config('cargo.diesel.cap_bp'));

        return max(-$cap, min($cap, (int) round($moveBp * $sensitivity)));
    }

    public function apply(int $cents, int $adjustmentBp): int
    {
        if ($adjustmentBp === 0) {
            return $cents;
        }

        return (int) max(0, round($cents * (10_000 + $adjustmentBp) / 10_000));
    }

    public function baselineFor(?PricingZone $zone = null): int
    {
        return $zone?->diesel_baseline_cents ?? (int) config('cargo.diesel.baseline_cents');
    }

    public function currentPriceCents(): ?int
    {
        return $this->currentPrice()?->price_per_litre_cents;
    }

    public function currentPrice(): ?DieselPrice
    {
        return $this->prices->current();
    }
}
