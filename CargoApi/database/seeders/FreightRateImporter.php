<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Pricing\Models\FreightRate;
use App\Domain\Pricing\Models\FreightService;
use Illuminate\Support\Facades\File;
use RuntimeException;

class FreightRateImporter
{
    private const SERVICES = [
        'general' => [FreightService::AirGeneral, 5000, true, '4–5 days'],
        'express' => [FreightService::AirExpress, 5000, true, '1–3 days'],
        'land-branch' => [FreightService::LandBranch, 5000, true, '1–4 days from loading confirmation'],
        'land-door' => [FreightService::LandDoor, 5000, true, null],
        'lcl-door' => [FreightService::SeaLclDoor, 500, true, null],
        'lcl-pier' => [FreightService::SeaLclPier, 500, false, null],
        'roro-cbm' => [FreightService::SeaRoroVolume, 500, true, null],
        'roro-kg' => [FreightService::SeaRoroWeight, 250_000, true, null],
    ];

    public function seed(bool $dryRun): array
    {
        $catalog = json_decode(File::get(database_path('seeders/data/road2go-2026.json')), true, flags: JSON_THROW_ON_ERROR);
        $report = [];
        foreach (self::SERVICES as $key => [$service, $included, $inbound, $leadTime]) {
            $lanes = collect($catalog[$key] ?? []);
            if ($lanes->isEmpty()) {
                throw new RuntimeException("The published {$key} rates are missing.");
            }

            [$mode] = explode('-', $service->value, 2);
            $report[$mode] ??= [$mode, 0, 0];
            $places = $lanes->countBy(fn (array $lane) => mb_strtolower($lane['place']));
            $outboundHub = $service === FreightService::AirExpress ? 'Manila Airport' : 'Manila';
            $inboundHub = $mode === 'air' ? 'Manila Airport' : 'Manila';

            foreach ($lanes as $lane) {
                $place = $lane['place'];
                if ($places[mb_strtolower($place)] > 1) {
                    $place .= ', '.$lane['area'];
                }

                $base = (int) round($lane['minimum'] * 100);
                $excess = (int) round($lane['unitRate'] * 100);
                if ($mode === 'sea' && $base * 1000 !== $included * $excess) {
                    throw new RuntimeException("The {$key} rate for {$place} cannot use a starting price plus excess.");
                }

                $values = [
                    'included_milli' => $included,
                    'base_cents' => $base,
                    'excess_cents' => $excess,
                    'bulk_excess_cents' => isset($lane['bulkRate']) ? (int) round($lane['bulkRate'] * 100) : null,
                    'lead_time' => $leadTime,
                    'listed' => true,
                ];

                $routes = [[$outboundHub, $place]];
                if ($inbound) {
                    $routes[] = [$place, $inboundHub];
                }
                foreach ($routes as [$origin, $destination]) {
                    $identity = ['service' => $service->value, 'origin' => $origin, 'destination' => $destination];
                    $added = $dryRun
                        ? ! FreightRate::query()->where($identity)->exists()
                        : FreightRate::query()->firstOrCreate($identity, $values)->wasRecentlyCreated;
                    $report[$mode][$added ? 1 : 2]++;
                }
            }
        }

        return array_values($report);
    }
}
