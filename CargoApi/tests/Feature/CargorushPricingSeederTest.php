<?php

declare(strict_types=1);

use App\Domain\Customer\Models\Customer;
use App\Domain\Pricing\Models\DieselPrice;
use App\Domain\Pricing\Models\FreightRate;
use App\Domain\Pricing\Models\PricingBracket;
use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Pricing\Models\PublishedRateBook;
use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Tenancy\Support\Tenant;
use Database\Seeders\CargorushPricingSeeder;

it('seeds only the CargoRush Contis card from the production command', function (): void {
    $cargo = $this->makeCompany('CargoRush', 'cargorush-trucking-services');
    $options = ['--class' => 'ContisCustomerRateSeeder', '--force' => true];
    $this->artisan('db:seed', $options)->expectsOutputToContain('Added 36 Contis rates')->assertSuccessful();
    $this->artisan('db:seed', $options)->expectsOutputToContain('No changes made')->assertSuccessful();

    expect(Customer::count())->toBe(0);
    $this->asCompany($cargo, function (): void {
        $customer = Customer::sole();
        expect($customer->name)->toBe('Contis')
            ->and($customer->rates()->bookable()->count())->toBe(36)
            ->and(PricingZone::count())->toBe(0);
    });
});

it('previews and installs the full CargoRush card without copying prices to another operator', function (): void {
    $cargo = $this->makeCompany('CargoRush', 'cargorush-trucking-services');
    $seeder = app(CargorushPricingSeeder::class);
    $plan = $seeder->install(dryRun: true);
    expect($plan)->toMatchArray([
        'Truck quotation prices' => 3, 'Company bands' => 17, 'Company rates' => 51,
        'CDI CDO rates' => 51, 'Contis rates' => 36, 'Safeexpress rates' => 117,
        'Air freight rates' => 76, 'Land freight rates' => 268, 'Sea freight rates' => 110,
    ]);
    $this->asCompany($cargo, function (): void {
        expect(Customer::count())->toBe(0)
            ->and(TruckSize::count())->toBe(0)
            ->and(PricingZone::count())->toBe(0)
            ->and(FreightRate::count())->toBe(0)
            ->and(DieselPrice::count())->toBe(0)
            ->and(PublishedRateBook::count())->toBe(0);
    });

    expect($seeder->install())->toEqual($plan)
        ->and(app(Tenant::class)->id())->toBe($this->company->id)
        ->and(Customer::count())->toBe(0)
        ->and(PricingZone::count())->toBe(0)
        ->and(FreightRate::count())->toBe(0)
        ->and($this->company->fresh()->trucking_charge_overrides)->toBeNull();

    $this->asCompany($cargo, function () use ($cargo): void {
        $book = PublishedRateBook::findOrFail(PublishedRateBook::ROAD2GO_2026);
        expect($book->rates['l300'])->not->toBeEmpty()
            ->and($book->rates['6w'])->not->toBeEmpty()
            ->and(FreightRate::count())->toBe(454)
            ->and($cargo->fresh()->trucking_charge_overrides)->toBe(['late_cancel' => 5000])
            ->and(DieselPrice::sole()->price_per_litre_cents)->toBe(8000);

        $small = TruckSize::where('key', 'small-truck')->sole();
        expect($small->quotationPricingMode())->toBe('combined')
            ->and($small->quotation_weight_tier)->toEqual(['base_cents' => 150000, 'per_kg_cents' => 4500, 'included_grams' => 15000])
            ->and($small->quotation_distance_tier)->toEqual(['base_cents' => 12000, 'included_metres' => 15000])
            ->and(TruckSize::whereNotNull('quotation_per_km_cents')->pluck('quotation_per_km_cents', 'key')->all())->toEqual([
                'small-truck' => 12000, 'standard-truck' => 15000, '10-wheeler' => 30000,
            ]);

        $cdi = Customer::where('name', 'like', '%CDI%')->sole();
        $rate = $cdi->rates()->where('label', 'like', 'A1%Small Truck')->sole();
        expect(PricingZone::count())->toBe(17)
            ->and(PricingBracket::count())->toBe(51)
            ->and($cdi->rates()->count())->toBe(51)
            ->and($rate->isTransferredBand())->toBeTrue()
            ->and($rate->source_bracket_id)->toBeNull()
            ->and($rate->zone_rate['bracket']['truck_size_id'])->toBe($small->id)
            ->and($rate->zone_rate['bracket']['diesel_step_cents'])->toBe(1400)
            ->and($rate->cardCrewRates())->toEqual(['driver_salary_cents' => 50000, 'helper_salary_cents' => 40000, 'allowance_cents' => 15000])
            ->and($rate->amount_cents)->toBe(379600);

        $safe = Customer::where('name', 'Safeexpress')->sole();
        $aurora = $safe->rates()->where('label', 'AURORA · AUV')->sole();
        expect($safe->rates()->count())->toBe(117)
            ->and($safe->rateFuelPreference())->toEqual(['mode' => 'fixed', 'price_per_litre_cents' => 8500])
            ->and($aurora->amount_cents)->toBe(786576)
            ->and($aurora->cardCrewRates())->toEqual(['driver_salary_cents' => 120000, 'helper_salary_cents' => 100000, 'allowance_cents' => 100000])
            ->and($safe->rates()->where('label', 'AURORA · 4-wheeler')->sole()->cardCrewRates()['driver_salary_cents'])->toBeNull();
    });
});

it('preserves operator edits and independent rates on repeat installations', function (): void {
    $this->company->update(['code' => 'cargorush-trucking-services']);
    $this->artisan('cargo:seed-pricing')->assertSuccessful();
    $safe = Customer::where('name', 'Safeexpress')->sole();
    $safe->forceFill(['customer_rate_fuel' => ['mode' => 'live', 'price_per_litre_cents' => null]])->save();
    $aurora = $safe->rates()->where('label', 'AURORA · AUV')->sole();
    $aurora->update(['label' => 'Edited', 'amount_cents' => 123456]);
    $cdi = Customer::where('name', 'like', '%CDI%')->sole()->rates()->first();
    $cdi->update(['amount_cents' => 112233]);
    $bracket = PricingBracket::findOrFail($cdi->zone_rate['company_bracket']['id']);
    $bracket->update(['base_cents' => 555555]);
    $lane = FreightRate::first();
    $lane->update(['base_cents' => 98765, 'listed' => false]);
    $truck = TruckSize::where('key', 'small-truck')->sole();
    $truck->update(['quotation_per_km_cents' => 7777]);
    $this->company->forceFill(['trucking_charge_overrides' => ['late_cancel' => 0]])->save();

    expect(array_sum(app(CargorushPricingSeeder::class)->install()))->toBe(0)
        ->and($safe->fresh()->rateFuelPreference()['mode'])->toBe('live')
        ->and($safe->rates()->count())->toBe(117)
        ->and($aurora->fresh()->amount_cents)->toBe(123456)
        ->and($cdi->fresh()->amount_cents)->toBe(112233)
        ->and($bracket->fresh()->base_cents)->toBe(555555)
        ->and($lane->fresh()->base_cents)->toBe(98765)
        ->and($lane->fresh()->listed)->toBeFalse()
        ->and($truck->fresh()->quotation_per_km_cents)->toBe(7777)
        ->and($this->company->fresh()->trucking_charge_overrides)->toBe(['late_cancel' => 0]);
});

it('flags incompatible truck capacities and empty source bands during preview', function (): void {
    $cargo = $this->makeCompany('CargoRush', 'cargorush-trucking-services');
    $this->asCompany($cargo, function (): void {
        $truck = TruckSize::create(['key' => 'custom', 'name' => 'Custom', 'cbm' => 17]);
        $this->artisan('cargo:seed-pricing --dry-run')->expectsOutputToContain('requires 17 CBM')->assertFailed();
        $truck->update(['cbm' => 18]);
        PricingZone::create(['code' => 'EMPTY', 'name' => 'Empty', 'min_km' => 0]);
        $this->artisan('cargo:seed-pricing --dry-run')->expectsOutputToContain('no active pricing bands')->assertFailed();
        expect(Customer::count())->toBe(0)->and(TruckSize::count())->toBe(1);
    });
});

it('refuses an absent company and rolls back the install for an ambiguous account', function (): void {
    $this->artisan('cargo:seed-pricing', ['--dry-run' => true])->assertFailed();
    $this->company->update(['code' => 'cargorush-trucking-services']);
    foreach (['Safeexpress', 'Safe Express'] as $name) {
        Customer::create(['name' => $name, 'contact' => '']);
    }
    $before = TruckSize::orderBy('id')->get()->toArray();
    $this->artisan('cargo:seed-pricing')->expectsOutputToContain('duplicate or inactive Safeexpress')->assertFailed();
    expect(Customer::count())->toBe(2)
        ->and(PublishedRateBook::count())->toBe(0)
        ->and(PricingZone::count())->toBe(0)
        ->and(TruckSize::orderBy('id')->get()->toArray())->toBe($before)
        ->and(DieselPrice::count())->toBe(0)
        ->and($this->company->fresh()->trucking_charge_overrides)->toBeNull();
});
