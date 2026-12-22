<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Customer\Models\Customer;
use App\Domain\Pricing\Models\PricingBracket;
use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Pricing\Models\TruckCategory;
use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class ContisRateCardSeeder extends Seeder
{
    private const FIRST_DIESEL_PESO = 89;

    private const LAST_DIESEL_PESO = 117;

    private const FORMULA_REFERENCE_PESO = 35;

    private const CHILLED_SIZES = [
        [10, '10 CBM / 4W'],
        [17, '17 CBM / 6W Forward Van'],
        [22, '22 CBM / 6W Forward Van'],
    ];

    // Formula inputs from DIESEL-ZONE RATE REFERENCE. Zones after A use the subsidy card's bands.
    private const CHILLED_BANDS = [
        // Zone, first km, last km, diesel step, formula bases for 10, 17 and 22 CBM (pesos).
        ['A',    1,  40,   6.4,        3746,       4118,        7584.29],
        ['B',   41,  80,  12.8,        4193,       4672,        8505.65],
        ['C',   81, 120,  16.32653,    5096,       5827.00004, 10341.765],
        ['D',  121, 160,  23.850085,   5222.018,   6368.0179,  10860.646],
        ['E1', 161, 200,  33.333333,   9093,      10620.00003, 19076.251],
        ['E2', 161, 200,  54.308094,  10715.97,   10897.97128, 22841.051],
        ['F',  201, 240,  54.308094,  14226.97,   16587.97128, 30272.537],
        ['G',  241, 280,  56.888889,  15895,      18318.99999, 33882.333],
        ['H',  281, 320,  60.444444,  17564,      21488.00003, 37514.669],
        ['I',  321, 360,  67.555556,  19232,      23878.99997, 41231.484],
        ['J',  361, 400,  74.666667,  20901,      26342.99997, 42089.594],
        ['K',  401, 440,  81.777778,  22569,      29015.99998, 43947.409],
        ['L',  441, 480,  88.888889,  24237,      31689.99999, 45805.224],
        ['M',  481, 520,  96,         25906,      34364,       47663.333],
        ['N',  521, 560, 103.111111,  27574,      37038.00001, 48321.149],
    ];

    public function run(Tenant $tenant): void
    {
        $company = $tenant->company();

        if ($company === null) {
            throw new RuntimeException('Select a company with cargo:load-contis-card.');
        }

        DB::transaction(function () use ($company): void {
            Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();

            $dry = $this->category('dry-goods', 'Dry Goods');
            $freezer = $this->category('freezer', 'Freezer / Reefer');
            $contisCodes = array_map(static fn (array $band): string => 'CHILLED-'.$band[0], self::CHILLED_BANDS);

            PricingZone::withTrashed()->whereNull('truck_category_id')->whereNotIn('code', $contisCodes)
                ->update(['truck_category_id' => $dry->id]);
            PricingBracket::query()->whereNull('zone_id')->whereNull('truck_category_id')
                ->update(['truck_category_id' => $dry->id]);

            $sizes = [];
            foreach (self::CHILLED_SIZES as [$cbm, $name]) {
                $size = TruckSize::withTrashed()->firstOrNew(
                    ['cbm' => $cbm],
                    ['key' => "chilled-{$cbm}-cbm", 'name' => $name],
                );
                $this->saveSize($size);
                $sizes[] = $size;
            }

            foreach (self::CHILLED_BANDS as $position => [$code, $from, $to, $step, $base10, $base17, $base22]) {
                $zone = $this->zone($freezer, $code, $from, $to, $position);

                foreach ([$base10, $base17, $base22] as $index => $pesos) {
                    $size = $sizes[$index];
                    $this->line($zone, $size, $pesos, $step, $index);
                }
            }
        });
    }

    // The customer quotation only lists 22 CBM through E2. Leave company bands untouched.
    public function installCustomer(Tenant $tenant, bool $dryRun = false): int
    {
        return DB::transaction(function () use ($tenant, $dryRun): int {
            Company::query()->active()->whereKey($tenant->id())->lockForUpdate()->firstOrFail();
            $matches = Customer::withTrashed()->whereIn(DB::raw('LOWER(TRIM(name))'), ['contis', "conti's"])
                ->lockForUpdate()->limit(2)->get();
            $customer = $matches->first();
            if ($matches->count() > 1 || ($customer && ($customer->trashed() || $customer->status !== StatusValue::Active))) {
                throw new RuntimeException('Resolve the duplicate or inactive Contis account before installing its rates.');
            }
            if ($customer?->rates()->exists()) {
                return 0;
            }

            $category = TruckCategory::withTrashed()->firstOrNew(['key' => 'freezer'], ['name' => 'Freezer / Reefer']);
            $sizes = [];
            foreach (self::CHILLED_SIZES as [$cbm, $name]) {
                $sizes[] = TruckSize::withTrashed()->firstOrNew(['cbm' => $cbm], ['key' => "chilled-{$cbm}-cbm", 'name' => $name]);
            }
            foreach ([$category, ...$sizes] as $item) {
                if ($item->exists && ($item->trashed() || ! $item->isActive())) {
                    throw new RuntimeException("Contis requires an active {$item->name}.");
                }
                if (! $dryRun && ! $item->exists) {
                    $item->saveOrFail();
                }
            }
            if (! $dryRun) {
                $customer ??= Customer::create(['name' => 'Contis', 'contact' => '', 'status' => StatusValue::Active]);
            }

            $count = 0;
            foreach (self::CHILLED_BANDS as $position => $row) {
                [$code, $from, $to, $step] = $row;
                $zone = new PricingZone(['code' => $code, 'name' => "Reefer Zone {$code}", 'min_km' => $from, 'max_km' => $to + 1]);
                $bandId = (string) Str::ulid();
                foreach ($sizes as $index => $size) {
                    if ($size->cbm === 22 && $from > 200) {
                        continue;
                    }
                    $count++;
                    if ($dryRun) {
                        continue;
                    }
                    $line = $this->lineAttributes($size, $row[4 + $index], $step, $index);
                    $customer->rates()->make()->forceFill([
                        'label' => "{$code} \u{00B7} {$zone->band()} \u{00B7} Chilled ".self::CHILLED_SIZES[$index][1],
                        'amount_cents' => $line['base_cents'],
                        'zone_rate' => [
                            'band' => $zone->only(['code', 'name', 'min_km', 'max_km']),
                            'diesel_baseline_cents' => self::FIRST_DIESEL_PESO * 100,
                            'bracket' => array_diff_key($line, array_flip(['label', 'base_cents', 'position'])),
                            'truck_category_id' => $category->id,
                            'transferred' => true,
                            'company_band' => [
                                'id' => $bandId, 'position' => $position,
                                'truck_category_id' => $category->id, 'truck_category_key' => $category->key,
                            ],
                            'company_bracket' => ['id' => (string) Str::ulid(), 'position' => $index, 'truck_category_id' => null],
                        ],
                    ])->saveOrFail();
                }
            }

            return $count;
        });
    }

    private function category(string $key, string $name): TruckCategory
    {
        $category = TruckCategory::withTrashed()->firstOrNew(['key' => $key]);
        $category->name = $name;
        $category->status = 'active';
        $category->deleted_at = null;
        $category->save();

        return $category;
    }

    private function saveSize(TruckSize $size): void
    {
        $size->status = 'active';
        $size->deleted_at = null;
        $size->save();
    }

    private function zone(
        TruckCategory $category,
        string $code,
        int $from,
        int $to,
        int $position,
    ): PricingZone {
        $zone = PricingZone::withTrashed()->firstOrNew(['code' => "CHILLED-{$code}"]);
        $zone->fill([
            'name' => "Reefer Zone {$code}",
            'truck_category_id' => $category->id,
            'min_km' => $from,
            'max_km' => $to + 1,
            'diesel_baseline_cents' => self::FIRST_DIESEL_PESO * 100,
            'position' => $position,
            'status' => 'active',
            'notes' => 'Quotation Request - Conti\'s | DIESEL-ZONE RATE REFERENCE',
        ]);
        $zone->deleted_at = null;
        $zone->save();

        return $zone;
    }

    private function line(PricingZone $zone, TruckSize $size, float $basePesos, float $step, int $position): void
    {
        $line = $zone->brackets()->whereNull('truck_category_id')
            ->whereIn('label', [$size->cbm.' CBM chilled', $size->cbm.' CBM reefer'])->first()
            ?? $zone->brackets()->make();
        $line->fill($this->lineAttributes($size, $basePesos, $step, $position))->save();
    }

    private function lineAttributes(TruckSize $size, float $basePesos, float $step, int $position): array
    {
        return [
            'label' => $size->cbm.' CBM reefer',
            'truck_size_id' => $size->id,
            'min_km' => null,
            'max_km' => null,
            'base_cents' => (int) round($basePesos + (self::FIRST_DIESEL_PESO - self::FORMULA_REFERENCE_PESO) * $step) * 100,
            'per_km_cents' => 0,
            'per_kg_cents' => 0,
            'minimum_cents' => 0,
            'diesel_step_cents' => (int) round($step * 100),
            'diesel_rate_formula' => [
                'base_pesos' => $basePesos,
                'step_pesos' => $step,
                'reference_peso' => self::FORMULA_REFERENCE_PESO,
                'first_peso' => self::FIRST_DIESEL_PESO,
                'last_peso' => self::LAST_DIESEL_PESO,
            ],
            'position' => $position,
        ];
    }
}
