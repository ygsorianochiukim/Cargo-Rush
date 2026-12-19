<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Services;

use App\Domain\Tenancy\Models\Company;

final class FreightChargeSchedule
{
    public static function forMode(string $mode, ?Company $company, ?string $truck = null, ?string $truckId = null, bool $provisional = false): array
    {
        if ($mode === 'truck') {
            return TruckingChargeTerms::groups($company, $truck, truckId: $truckId, provisional: $provisional);
        }

        // Road2Go 2026 air pp. 1–4, land pp. 3 and 5, and sea pp. 2–5.
        $schedules = json_decode(file_get_contents(resource_path('data/freight-additional-charges.json')), true, flags: JSON_THROW_ON_ERROR);

        return array_map(fn (array $group): array => [
            'title' => $group['title'],
            'terms' => array_map(fn (array $row): array => [
                'label' => $row[0],
                'charges' => [['when' => $row[1], 'rate' => $row[2]]],
            ], $group['rows']),
        ], $schedules[$mode]);
    }
}
