<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Customer\Models\Customer;
use App\Domain\Pricing\Models\DieselPrice;
use App\Domain\Pricing\Models\PricingBracket;
use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Pricing\Models\PublishedRateBook;
use App\Domain\Pricing\Models\TruckCategory;
use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

class CargorushPricingSeeder extends Seeder
{
    private const CDI = 'Convenience Distribution Inc. (CDI) - CDO';

    private const QUOTATIONS = [
        'small-truck' => [
            'quotation_pricing_mode' => 'combined',
            'quotation_per_km_cents' => 12000,
            'quotation_distance_tier' => ['base_cents' => 12000, 'included_metres' => 15000],
            'quotation_weight_tier' => ['base_cents' => 150000, 'included_grams' => 15000, 'per_kg_cents' => 4500],
        ],
        'standard-truck' => ['quotation_per_km_cents' => 15000],
        '10-wheeler' => ['quotation_per_km_cents' => 30000],
    ];

    public function __construct(
        private readonly Tenant $tenant,
        private readonly CdiCustomerRateSeeder $cdi,
        private readonly SafeexpressRateImporter $safeexpress,
        private readonly FreightRateImporter $freight,
    ) {}

    public function run(): void
    {
        $this->install();
    }

    /** @return array<string, int> Number of additions by pricing section. */
    public function install(bool $dryRun = false): array
    {
        return DB::transaction(function () use ($dryRun): array {
            $company = Company::query()->active()->where('code', 'cargorush-trucking-services')->lockForUpdate()->first();
            if (! $company) {
                throw new RuntimeException('Create an active company with code cargorush-trucking-services before installing its prices.');
            }

            return $this->tenant->use($company, function () use ($company, $dryRun): array {
                $report = [];
                $missingBook = ! PublishedRateBook::query()->whereKey(PublishedRateBook::ROAD2GO_2026)->exists();
                if ($missingBook && ! $dryRun) {
                    (new Road2GoRateBookSeeder)->run();
                }
                $report['Published rate book'] = (int) $missingBook;

                $report['Truck quotation prices'] = $this->trucking($dryRun);
                $report['Cancellation rate'] = (int) ($company->trucking_charge_overrides === null);
                if ($report['Cancellation rate'] && ! $dryRun) {
                    $company->trucking_charge_overrides = ['late_cancel' => 5000];
                    $company->saveOrFail();
                }

                $report['Diesel price'] = (int) DieselPrice::query()->doesntExist();
                if ($report['Diesel price'] && ! $dryRun) {
                    DieselPrice::create([
                        'effective_on' => '2026-12-17',
                        'price_per_litre_cents' => 8000,
                        'source' => 'CargoRush pricing snapshot',
                    ]);
                }

                [$report['Company bands'], $report['Company rates']] = $this->bands($dryRun);
                $report['CDI CDO rates'] = $this->cdiRates($dryRun, $report['Company rates']);
                $report['Contis rates'] = (new ContisRateCardSeeder)->installCustomer($this->tenant, $dryRun);
                $report['Safeexpress rates'] = $this->safeexpress->seed($company, $dryRun, initializeCard: true);
                foreach ($this->freight->seed($dryRun) as [$mode, $added]) {
                    $report[ucfirst($mode).' freight rates'] = $added;
                }

                return $report;
            });
        }, 3);
    }

    private function trucking(bool $dryRun): int
    {
        if (! $dryRun) {
            (new TruckCategorySeeder)->run();
            (new TruckSizeSeeder)->run();
            foreach (['brand-new-truck' => 'Brand New Truck', 'recon-truck' => 'Recon Truck'] as $key => $name) {
                TruckCategory::withTrashed()->firstOrCreate(['key' => $key], [
                    'name' => $name, 'position' => $key === 'brand-new-truck' ? 100 : 101,
                ]);
            }
        }

        $added = 0;
        foreach (TruckSizeSeeder::SIZES as [$key, , $cbm]) {
            if (! isset(self::QUOTATIONS[$key])) {
                continue;
            }
            $size = TruckSize::withTrashed()->where('key', $key)->lockForUpdate()->first();
            if (($size && $size->cbm !== $cbm) || (! $size && TruckSize::withTrashed()->where('cbm', $cbm)->exists())) {
                throw new RuntimeException("Check the truck size for {$key}. The pricing snapshot requires {$cbm} CBM.");
            }
            if ($size && ($size->trashed() || ! $size->isActive()
                || $size->quotation_pricing_mode !== null || $size->quotation_per_km_cents !== null
                || $size->quotation_weight_tier !== null || $size->quotation_distance_tier !== null)) {
                continue;
            }
            if (! $dryRun) {
                $size->fill(self::QUOTATIONS[$key])->saveOrFail();
            }
            $added++;
        }

        return $added;
    }

    /** @return array{int, int} */
    private function bands(bool $dryRun): array
    {
        // Mixing two distance tables can change which band a booking selects.
        if (PricingZone::withTrashed()->exists() || PricingBracket::query()->exists()) {
            return [0, 0];
        }

        $bands = File::json(__DIR__.'/data/cargorush-company-bands.json', JSON_THROW_ON_ERROR);
        if (count($bands) !== 17 || array_sum(array_map('count', array_column($bands, 'brackets'))) !== 51) {
            throw new RuntimeException('The CargoRush rate file must contain 17 bands and 51 rates.');
        }
        $count = 0;
        $categories = TruckCategory::withTrashed()->get()->keyBy('key');
        $sizes = TruckSize::withTrashed()->get()->keyBy('key');
        foreach ($bands as $band) {
            $brackets = $band['brackets'];
            unset($band['brackets']);
            $count += count($brackets);
            $zone = $dryRun ? null : PricingZone::create($band);
            foreach ($brackets as $bracket) {
                $category = $categories->get($bracket['category']);
                $size = $sizes->get($bracket['size']);
                foreach ([$category, $size] as $item) {
                    if ($item && ($item->trashed() || ! $item->isActive())) {
                        throw new RuntimeException("The company bands require an active {$item->name}.");
                    }
                }
                if ($dryRun) {
                    continue;
                }
                $bracket['truck_category_id'] = $category?->id ?? throw new RuntimeException('Missing category '.$bracket['category']);
                $bracket['truck_size_id'] = $size?->id ?? throw new RuntimeException('Missing truck size '.$bracket['size']);
                unset($bracket['category'], $bracket['size']);
                $zone->brackets()->create($bracket);
            }
        }

        return [count($bands), $count];
    }

    private function cdiRates(bool $dryRun, int $newCompanyRates): int
    {
        $matches = Customer::withTrashed()->whereRaw('LOWER(TRIM(name)) = ?', [strtolower(self::CDI)])
            ->lockForUpdate()->limit(2)->get();
        $customer = $matches->first();
        if ($matches->count() > 1 || ($customer && ($customer->trashed() || $customer->status !== StatusValue::Active))) {
            throw new RuntimeException('Resolve the duplicate or inactive CDI CDO account before installing its rates.');
        }
        if ($customer?->rates()->exists()) {
            return 0;
        }
        if ($dryRun) {
            $count = $newCompanyRates ?: PricingZone::active()->withCount('brackets')->get()->sum('brackets_count');
            if (! $count) {
                throw new RuntimeException('There are no active pricing bands with rates in this company.');
            }

            return $count;
        }

        $customer ??= Customer::create(['name' => self::CDI, 'contact' => '', 'status' => StatusValue::Active]);

        return $this->cdi->copyTo($customer, independent: true)['new'];
    }
}
