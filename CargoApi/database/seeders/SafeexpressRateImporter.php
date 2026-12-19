<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Customer\Models\Customer;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Tenancy\Models\Company;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

class SafeexpressRateImporter
{
    private const TRUCKS = ['AUV' => 9, '4-wheeler' => 7.5, '6-wheeler' => 6];

    public function seed(Company $company, bool $dryRun = false, bool $initializeCard = false): int
    {
        $lines = File::lines(database_path('seeders/data/safeexpress-cdo-march-2026.csv'))->skip(1)->filter()->all();
        if (count($lines) !== 39) {
            throw new RuntimeException('The March 2026 Safeexpress rate file must contain 39 destinations.');
        }

        return DB::transaction(function () use ($company, $lines, $dryRun, $initializeCard): int {
            Company::query()->lockForUpdate()->findOrFail($company->id);
            $matches = Customer::withTrashed()
                ->whereRaw("LOWER(REPLACE(REPLACE(name, ' ', ''), '-', '')) IN (?, ?)", ['safeexpress', 'safexpress'])
                ->limit(2)->get();
            $customer = $matches->first();
            if ($matches->count() > 1 || ($customer && ($customer->trashed() || $customer->status !== StatusValue::Active))) {
                throw new RuntimeException('Resolve the duplicate or inactive Safeexpress account before importing its rates.');
            }

            if ($initializeCard && $customer?->rates()->exists()) {
                return 0;
            }
            if (! $customer && ! $dryRun) {
                $customer = new Customer(['name' => 'Safeexpress', 'contact' => '', 'status' => StatusValue::Active]);
                if ($initializeCard) {
                    $customer->customer_rate_fuel = ['mode' => 'fixed', 'price_per_litre_cents' => 8500];
                }
                $customer->saveOrFail();
            }

            $existing = $customer?->rates()->pluck('label')->map(fn (string $label): string => mb_strtolower(trim($label)))->flip() ?? collect();
            $added = 0;
            foreach ($lines as $line) {
                $row = str_getcsv($line, escape: '');
                if (count($row) !== 5 || ! trim($row[0]) || count(array_filter(array_slice($row, 1), 'is_numeric')) !== 4) {
                    throw new RuntimeException('Invalid destination, distance or price in the Safeexpress rate file.');
                }
                [$destination, $oneWayM, $auv, $fourWheeler, $sixWheeler] = $row;
                foreach (array_combine(array_keys(self::TRUCKS), [$auv, $fourWheeler, $sixWheeler]) as $truck => $pesos) {
                    $label = "{$destination} · {$truck}";
                    if ($existing->has(mb_strtolower($label))) {
                        continue;
                    }

                    $added++;
                    if ($dryRun) {
                        continue;
                    }

                    $base = (float) $pesos;
                    $customer->rates()->make([
                        'label' => $label,
                        'amount_cents' => (int) round($base * 100),
                        'notes' => 'Cagayan Warehouse · March 2026 workbook, Base / Current Rate',
                    ])->forceFill(['route_fuel' => [
                        'origin' => 'Cagayan Warehouse',
                        'round_trip_m' => (int) $oneWayM * 2,
                        'km_per_litre' => self::TRUCKS[$truck],
                        'baseline_cents' => 6000,
                        'source_base_pesos' => $base,
                        ...($initializeCard && $label === 'AURORA · AUV' ? ['crew_rates' => [
                            'driver_salary_cents' => 120000,
                            'helper_salary_cents' => 100000,
                            'allowance_cents' => 100000,
                        ]] : []),
                    ]])->saveOrFail();
                }
            }

            return $added;
        }, 3);
    }
}
