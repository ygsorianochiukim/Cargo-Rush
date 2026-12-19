<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Tenancy\Models\Company;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CargorushRouteQuotationRateSeeder extends Seeder
{
    private const REFERENCE_KM = 80;

    // CargoRush Zone B base trip charges in centavos at the card's ₱85/L diesel baseline.
    private const BASE_CHARGE_CENTS = [
        'small-truck' => 515_900,
        'standard-truck' => 737_700,
        '10-wheeler' => 1_422_700,
    ];

    public function run(): void
    {
        $companyId = Company::query()->active()->where('code', 'cargorush-trucking-services')->value('id');
        if ($companyId === null) {
            $this->command?->warn('No active Cargorush Trucking Services company was found.');

            return;
        }

        DB::transaction(function () use ($companyId): void {
            foreach (self::BASE_CHARGE_CENTS as $key => $baseCents) {
                TruckSize::acrossCompanies()->where('company_id', $companyId)->active()
                    ->where('key', $key)
                    ->whereNull('quotation_per_km_cents')
                    ->whereNull('quotation_weight_tier')
                    ->whereNull('quotation_pricing_mode')
                    ->update(['quotation_per_km_cents' => (int) round($baseCents / self::REFERENCE_KM)]);
            }
        });
    }
}
