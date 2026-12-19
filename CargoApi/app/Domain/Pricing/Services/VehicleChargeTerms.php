<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Services;

use App\Domain\Pricing\Models\TruckSize;

final class VehicleChargeTerms
{
    public array $fields = [];
    private array $percentages = [];

    // Retain existing published terms and company overrides only for matching vehicle classes.
    private const LEGACY = [
        'l300' => ['free_hours' => 9, 'wait' => 35_000, 'billable_hours' => 3, 'demurrage' => 5000,
            'new_hours' => 6, 'new_rate' => 10_000, 'cluster' => 45_000, 'outer' => 70_000],
        'six' => ['free_hours' => 9, 'wait' => 70_000, 'billable_hours' => 3, 'demurrage' => 5000,
            'new_hours' => 6, 'new_rate' => 10_000, 'cluster' => 75_000, 'outer' => 100_000],
        'ten' => ['wait_hours' => 4, 'demurrage' => 5000, 'new_hours' => 6, 'new_rate' => 10_000],
    ];

    private readonly ?string $legacy;
    private readonly bool $reefer;

    public function __construct(
        private readonly TruckSize $size,
        private readonly array $overrides,
        private readonly bool $provisional = false,
    )
    {
        $this->reefer = preg_match('/\b(?:reefer|refrigerated)\b/i', $size->name) === 1 && $size->wheels() !== 6;
        $this->legacy = match (true) {
            preg_match('/\bL[\s-]*300\b/i', $size->name) === 1 => 'l300',
            preg_match('/\b6[\s-]*w(?:heel(?:er)?s?)?\b/i', $size->name) === 1 => 'six',
            preg_match('/\b10[\s-]*w(?:heel(?:er)?s?)?\b/i', $size->name) === 1 => 'ten',
            $this->reefer => 'six',
            default => null,
        };
    }

    private function field(string $key, string $label, string $unit, bool $published = true): ?string
    {
        $id = 'truck_'.$this->size->id.'_'.$key;
        $default = $published ? (self::LEGACY[$this->legacy][$key] ?? null) : null;
        if ($default !== null) {
            $default = $this->overrides[$this->legacy.'_'.$key] ?? $default;
        }
        // An explicit blank clears a published value. Zero is a valid agreed price.
        $value = array_key_exists($id, $this->overrides) ? $this->overrides[$id] : $default;
        $example = $this->size->cbm > 17 ? 'six' : 'l300';
        $sample = self::LEGACY[$this->legacy][$key] ?? self::LEGACY[$example][$key];
        $this->fields[] = [
            'truck_id' => $this->size->id, 'id' => $id, 'key' => $key, 'label' => $label, 'unit' => $unit, 'value' => $value,
            'sample' => $sample,
        ];

        // Leave the editor value untouched. Only this estimate can opt in to examples.
        if ($this->provisional && $value === null) {
            $value = $sample;
        }
        if ($unit === 'percent' && $value !== null) {
            $this->percentages[$key] = $value;
        }

        return $value === null ? null : TruckingChargeTerms::format($unit, $value);
    }

    public function waiting(): array
    {
        $charges = [];
        $threshold = null;
        if ($this->legacy === 'ten') {
            $threshold = $this->field('wait_hours', 'Demurrage threshold (additional hours)', 'count');
            $demurrageWhen = $threshold === null ? 'The agreed demurrage threshold is reached.'
                : "Demurrage applies at $threshold additional hours from check-in.";
        } else {
            $free = $this->field('free_hours', 'Waiting allowance (hours)', 'count');
            $wait = $this->field('wait', 'Waiting charge per hour', 'money');
            $limit = $this->field('billable_hours', 'Hourly charge limit (hours)', 'count');
            if ($wait !== null || $free !== null || $limit !== null) {
                $charges[] = [
                    'when' => $free === null ? 'Waiting exceeds the agreed allowance.' : "Waiting exceeds $free hours from check-in to receiving.",
                    'rate' => $wait === null ? 'Confirm rate before dispatch' : "$wait per hour".($limit === null ? '' : " for up to $limit hours"),
                ];
            }
            $demurrageWhen = $limit === null ? 'The agreed demurrage threshold is reached.'
                : "Demurrage applies after more than $limit additional hours beyond ".($free === null ? 'the waiting allowance.' : "the $free-hour allowance.");
        }
        $demurrage = $this->field('demurrage', 'Demurrage', 'percent');
        $hours = $this->field('new_hours', 'Extended wait threshold (additional hours)', 'count');
        $rate = $this->field('new_rate', 'Extended wait charge', 'percent');
        if ($demurrage !== null || $threshold !== null) {
            $charges[] = [
                'when' => $demurrageWhen,
                'rate' => $demurrage === null ? 'Confirm rate before dispatch' : "$demurrage of the trucking rate",
                'freight_bp' => $this->percentages['demurrage'] ?? null,
            ];
        }
        if ($rate !== null || $hours !== null) {
            $charges[] = [
                'when' => $hours === null ? 'The agreed extended waiting period is reached.'
                    : "The extended-wait rate applies at $hours additional hours".($this->legacy === 'ten' ? ' from check-in.' : '.'),
                'rate' => $rate === null ? 'Confirm rate before dispatch' : "$rate of the trucking rate",
                'freight_bp' => $this->percentages['new_rate'] ?? null,
            ];
        }

        return $charges ?: [['when' => 'Loading or unloading exceeds the agreed waiting time.', 'rate' => 'Confirm rate before dispatch']];
    }

    public function stops(): array
    {
        $cluster = $this->field('cluster', 'Same city or delivery cluster', 'money', ! $this->reefer);
        $outer = $this->field('outer', 'Nearby city outside the cluster', 'money', ! $this->reefer);
        if ($cluster === null && $outer === null) {
            return [['when' => 'An additional delivery stop is requested.', 'rate' => 'Confirm rate before dispatch']];
        }

        return [
            ['when' => 'Extra stop in the same city or delivery cluster.', 'rate' => $cluster === null ? 'Confirm rate before dispatch' : "$cluster per stop"],
            ['when' => 'Extra stop in a nearby city outside the delivery cluster.', 'rate' => $outer === null ? 'Confirm rate before dispatch' : "$outer per stop"],
        ];
    }
}
