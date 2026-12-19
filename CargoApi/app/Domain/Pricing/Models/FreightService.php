<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Models;

enum FreightService: string
{
    case AirGeneral = 'air-general';
    case AirExpress = 'air-express';
    case LandBranch = 'land-branch';
    case LandDoor = 'land-door';
    case SeaLclDoor = 'sea-lcl-door';
    case SeaLclPier = 'sea-lcl-pier';
    case SeaRoroVolume = 'sea-roro-volume';
    case SeaRoroWeight = 'sea-roro-weight';

    /** @return list<self> */
    public static function forMode(string $mode): array
    {
        return array_values(array_filter(self::cases(), fn (self $service) => str_starts_with($service->value, $mode.'-')));
    }

    public function label(): string
    {
        return match ($this) {
            self::AirGeneral => 'General cargo',
            self::AirExpress => 'Express cargo',
            self::LandBranch => 'Door to branch',
            self::LandDoor => 'Door to door',
            self::SeaLclDoor => 'LCL door to door',
            self::SeaLclPier => 'LCL pier to pier',
            self::SeaRoroVolume => 'RoRo by volume',
            self::SeaRoroWeight => 'RoRo by weight',
        };
    }

    public function unit(): string
    {
        return match ($this) {
            self::SeaLclDoor, self::SeaLclPier, self::SeaRoroVolume => 'CBM',
            default => 'kg',
        };
    }
}
