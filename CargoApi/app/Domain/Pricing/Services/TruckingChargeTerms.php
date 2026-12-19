<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Services;

use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Tenancy\Models\Company;
use Illuminate\Support\Collection;

final class TruckingChargeTerms
{
    // Road2Go Trucking Rates 2026, pp. 8–10. Money is stored in centavos and percentages in basis points.
    private const GROUPS = [
        'Loading and unloading labor' => [
            ['Handling labor (mano)', [['Additional loading or unloading workers are needed.', ':mano per worker']], [
                'mano' => ['Mano per head', 'money', 100_000],
            ]],
        ],
        'Waiting time and demurrage' => [],
        'Extra delivery stops' => [
            ['Remote or out-of-way stop', [['An extra stop is remote or requires a detour.', 'Separate quote for approval']], []],
        ],
        'Backload and return delivery' => [
            ['Full return', [['All items are returned.', ':full_return of the original freight charge']], [
                'full_return' => ['Full return', 'percent', 10_000],
            ]],
            ['Partial return', [['Only the undelivered items are returned.', ':partial_return of the original freight charge']], [
                'partial_return' => ['Partial delivery return', 'percent', 5000],
            ]],
            ['Return load (backload)', [['The return load is at least :backload_share of the original shipment.', ':backload_rate of the original freight charge']], [
                'backload_share' => ['Backload threshold as a share of shipment', 'percent', 2500],
                'backload_rate' => ['Backload charge', 'percent', 5000],
            ]],
            ['Light return load', [['The return load is under :light_backload_kg kg and a scheduled trip is available.', 'No backload charge']], [
                'light_backload_kg' => ['Free backload threshold (kg)', 'count', 50],
            ]],
            ['Separate pickup (pullout)', [['A separate trip is required to collect the cargo.', ':pullout of the new trip’s freight charge']], [
                'pullout' => ['Pullout', 'percent', 10_000],
            ]],
        ],
        'Return delays and diversions' => [
            ['Nearby diversion', [['A return causes a significant delay or requires a diversion in the local area.', ':nearby_diversion added to the original freight charge']], [
                'nearby_diversion' => ['Nearby diversion', 'money', 100_000],
            ]],
            ['Diversion to another area', [['The diversion goes beyond the local area or into another city.', 'Minimum :outer_diversion']], [
                'outer_diversion' => ['Outer diversion minimum', 'money', 200_000],
            ]],
            ['Remote diversion', [
                ['The diversion is far from the original drop-off.', 'Minimum :far_diversion for the first :far_diversion_km km'],
                ['The remote diversion exceeds :far_diversion_km km.', 'Separate quote for the extra distance'],
            ], [
                'far_diversion' => ['Far-flung diversion minimum', 'money', 300_000],
                'far_diversion_km' => ['Distance covered by the far-flung minimum (km)', 'count', 5],
            ]],
        ],
        'Expenses billed at cost' => [
            ['Documented expenses', [['Tolls, parking, gate passes, permits, CSE passes, jack-wrap or other receipted expenses are incurred.', 'Actual amount shown on receipts']], []],
        ],
        'Cancellations' => [
            ['Last-minute cancellation', [['A confirmed booking is cancelled at short notice. Confirm the cutoff when booking.', ':late_cancel of the freight charge']], [
                'late_cancel' => ['Last-minute cancellation', 'percent', 7500],
            ]],
            ['On-site cancellation', [['The booking is cancelled after the truck arrives on-site.', ':onsite_cancel of the freight charge']], [
                'onsite_cancel' => ['Onsite cancellation', 'percent', 10_000],
            ]],
        ],
    ];

    /**
     * Settings supply all active vehicle types. Public rate cards list only bookable types.
     * A selected quotation uses the saved size ID, with a name fallback for older quotes.
     *
     * @param  Collection<int, TruckSize>|null  $sizes
     */
    public static function groups(
        ?Company $company,
        ?string $truck = null,
        ?Collection $sizes = null,
        ?string $truckId = null,
        bool $provisional = false,
    ): array {
        if ($sizes === null && $company !== null) {
            $query = TruckSize::acrossCompanies()->where('company_id', $company->id)->active()->smallestFirst();
            if ($truckId !== null) {
                $query->whereKey($truckId);
            } elseif ($truck !== null) {
                $query->whereRaw('LOWER(name) = LOWER(?)', [$truck]);
            } else {
                $query->hasQuotationRates();
            }
            $sizes = $query->get(['id', 'name', 'cbm']);
        }
        $sizes ??= collect();
        $selected = ($truck !== null || $truckId !== null) && $sizes->count() === 1;
        $provisional = $provisional && $selected;
        if ($sizes->isEmpty() && $truck !== null) {
            // Published services and older estimates can refer to a vehicle outside the active fleet.
            $sizes = collect([new TruckSize(['name' => $truck])]);
        }

        $groups = [];
        $overrides = $company?->trucking_charge_overrides ?? [];
        foreach (self::GROUPS as $title => $rows) {
            $terms = [];
            $fields = [];
            if (in_array($title, ['Waiting time and demurrage', 'Extra delivery stops'], true)) {
                foreach ($sizes as $size) {
                    $vehicle = new VehicleChargeTerms($size, $overrides, $provisional);
                    $charges = $title === 'Extra delivery stops' ? $vehicle->stops() : $vehicle->waiting();
                    $terms[] = self::term($size->name, $charges) + ['truck_id' => $size->id, 'cbm' => $size->cbm];
                    foreach ($vehicle->fields as $field) {
                        $fields[] = $field;
                    }
                }
            }
            foreach ($rows as [$label, $conditions, $amounts]) {
                $replacements = [];
                foreach ($amounts as $id => [$name, $unit, $default]) {
                    $value = $overrides[$id] ?? $default;
                    $fields[] = ['id' => $id, 'label' => $name, 'unit' => $unit, 'value' => $value];
                    $replacements[':'.$id] = self::format($unit, $value);
                }
                $terms[] = self::term($label, array_map(fn (array $condition): array => [
                    'when' => strtr($condition[0], $replacements),
                    'rate' => strtr($condition[1], $replacements),
                ], $conditions));
            }
            if ($terms === []) {
                continue;
            }
            $missing = $selected && in_array(null, array_column($fields, 'value'), true);
            $groups[] = [
                'title' => $provisional && $missing ? $title.' · Provisional rates' : $title,
                'has_unset_rates' => $missing,
                'terms' => $terms,
                'fields' => $fields,
                'note' => match ($title) {
                    'Waiting time and demurrage' => 'Confirm when additional hours start and whether hourly waiting, demurrage and extended-wait charges are combined for the booking.',
                    'Backload and return delivery' => 'Confirm how the return share is measured and which rate applies if both return-load rules are met.',
                    default => null,
                },
            ];
        }

        return $groups;
    }

    /** Customer-facing terms without the settings editor's fields and sample rates. */
    public static function schedule(Company $company, ?string $truck = null, ?string $truckId = null, bool $provisional = false, ?Collection $sizes = null): array
    {
        $groups = self::groups($company, $truck, $sizes, $truckId, $provisional);

        return array_map(fn (array $group): array => [
            'title' => $group['title'],
            'has_unset_rates' => $group['has_unset_rates'],
            'terms' => array_map(fn (array $term): array => [
                'label' => $term['label'],
                'charges' => $term['charges'],
            ], $group['terms']),
            'note' => $group['note'],
        ], $groups);
    }

    private static function term(string $label, array $charges): array
    {
        return [
            'label' => $label,
            'charges' => $charges,
            'notation' => implode(' ', array_map(fn (array $charge): string => $charge['when'].' '.$charge['rate'].'.', $charges)),
        ];
    }

    public static function format(string $unit, int $value): string
    {
        return match ($unit) {
            'money' => config('cargo.currency', 'PHP').' '.number_format($value / 100, 2),
            'percent' => rtrim(rtrim(number_format($value / 100, 2), '0'), '.').'%',
            default => (string) $value,
        };
    }

    public static function rules(array $groups): array
    {
        $rules = [];
        $ids = [];
        foreach ($groups as $group) {
            foreach ($group['fields'] as $field) {
                $max = match ($field['unit']) {
                    'money' => 99_999_999,
                    'percent' => 10_000,
                    default => 100_000,
                };
                $ids[] = $field['id'];
                $rules['values.'.$field['id']] = ['sometimes', isset($field['truck_id']) ? 'nullable' : 'required', 'integer', 'between:0,'.$max];
            }
        }

        return ['values' => ['required', 'array:'.implode(',', $ids)], ...$rules];
    }
}
