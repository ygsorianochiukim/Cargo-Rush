<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Customer\Models\Customer;
use App\Domain\Pricing\Models\PricingBracket;
use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Pricing\Models\TruckCategory;
use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Pricing\Services\FuelIndex;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class CdiCustomerRateSeeder extends Seeder
{
    public function __construct(private readonly Tenant $tenant, private readonly FuelIndex $fuel) {}

    public function run(): void
    {
        if ($this->tenant->company() === null) {
            throw new RuntimeException('Select the company and CDI account using cargo:seed-cdi-rates.');
        }

        $matches = Customer::query()->whereRaw('LOWER(name) = ?', ['cdi'])->limit(2)->get();
        if ($matches->count() !== 1) {
            throw new RuntimeException('Select the CDI account using cargo:seed-cdi-rates --customer=<id>.');
        }

        $this->copyTo($matches->sole());
    }

    /** @return array{bands: int, rates: int, new: int, existing: int} */
    public function copyTo(Customer $customer, bool $dryRun = false, bool $independent = false): array
    {
        if ($this->tenant->id() !== $customer->company_id) {
            throw new RuntimeException('The customer must belong to the selected company.');
        }

        return DB::transaction(function () use ($customer, $dryRun, $independent): array {
            $target = Customer::query()->lockForUpdate()->findOrFail($customer->id);
            if ($independent && (! $target->isCdiCdo() || $target->rates()->whereNull('rate_card_id')->bookable()->exists())) {
                throw new RuntimeException('Only CDI CDO without active customer rates can copy the company rate card.');
            }
            if (! $independent && $target->rates()->whereNotNull('zone_rate->company_band')->exists()) {
                throw new RuntimeException('This customer already has a separate rate card. Edit its rates directly.');
            }
            $categories = TruckCategory::withTrashed()->pluck('name', 'id');
            $sizes = TruckSize::withTrashed()->pluck('name', 'id');
            $bands = PricingZone::query()->active()->inBandOrder()
                ->whereHas('brackets')->with(['brackets', 'truckCategory:id,key'])->lockForUpdate()->get();
            if ($bands->isEmpty()) {
                throw new RuntimeException('There are no active pricing bands with rates in this company.');
            }

            $existing = $target->rates()->whereNotNull('source_bracket_id')->get()->keyBy('source_bracket_id');
            $report = ['bands' => $bands->count(), 'rates' => 0, 'new' => 0, 'existing' => 0];

            foreach ($bands as $band) {
                foreach ($band->brackets as $bracket) {
                    $rate = $existing->get($bracket->id) ?? $target->rates()->make();
                    $report['rates']++;
                    $report[$rate->exists ? 'existing' : 'new']++;
                    if ($dryRun || $rate->isTransferredBand()) {
                        continue;
                    }

                    $categoryId = $bracket->truck_category_id ?? $band->truck_category_id;
                    $truckClass = $categoryId === null ? null : $categories->get($categoryId);
                    $truckSize = $bracket->truck_size_id === null ? null : $sizes->get($bracket->truck_size_id);
                    $bandLabel = "{$band->code} · {$band->band()}";
                    $label = implode(' · ', array_filter([$bandLabel, $bracket->label, $truckClass, $truckSize]));
                    $rate->forceFill([
                        'source_bracket_id' => $independent ? null : $bracket->id,
                        'label' => Str::limit($label, 160, '…'),
                        'amount_cents' => $bracket->base_cents,
                        'notes' => $independent ? null : $this->notes($band, $bracket),
                        'zone_rate' => [
                            'band' => $band->only(['code', 'name', 'min_km', 'max_km']),
                            'diesel_baseline_cents' => $this->fuel->baselineFor($band),
                            'bracket' => $bracket->only([
                                'min_km', 'max_km', 'per_km_cents', 'per_kg_cents', 'minimum_cents',
                                'diesel_step_cents', 'diesel_rate_formula', 'truck_size_id',
                            ]) + ($independent ? $bracket->only(['driver_salary_cents', 'helper_salary_cents', 'allowance_cents']) : []),
                            'truck_category_id' => $categoryId,
                            ...($independent ? [
                                'transferred' => true,
                                'company_band' => [
                                    ...$band->only(['id', 'position', 'truck_category_id']),
                                    'truck_category_key' => $band->truckCategory?->key,
                                ],
                                'company_bracket' => $bracket->only(['id', 'position', 'truck_category_id']),
                            ] : []),
                        ],
                    ])->saveOrFail();
                }
            }

            return $report;
        }, 3);
    }

    private function notes(PricingZone $band, PricingBracket $bracket): string
    {
        $money = static fn (int $cents): string => '₱'.number_format($cents / 100, 2);
        $terms = ["Imported from {$band->name} ({$band->band()})."];
        foreach (['per_km_cents' => '/km', 'per_kg_cents' => '/kg', 'minimum_cents' => ' minimum'] as $field => $unit) {
            if ($bracket->{$field} > 0) {
                $terms[] = $money($bracket->{$field}).$unit.'.';
            }
        }
        $baseline = $money($this->fuel->baselineFor($band)).'/L';
        $terms[] = $bracket->hasDieselStep()
            ? 'Diesel baseline '.$baseline.' with '.$money($bracket->diesel_step_cents).' per ₱1/L change.'
            : 'Company diesel percentage adjustment against '.$baseline.'.';

        return implode(' ', $terms);
    }
}
