<?php

declare(strict_types=1);

use App\Domain\Billing\Services\PricingService;
use App\Domain\Customer\Models\Customer;
use App\Domain\Driver\Models\Driver;
use App\Domain\Identity\Models\User;
use App\Domain\Pricing\Models\DieselPrice;
use App\Domain\Shared\Enums\Role;
use App\Domain\Trip\Models\Trip;

beforeEach(function (): void {
    config(['cargo.customer_pricing_enabled' => true]);
});

it('uses the saved CDI fuel preference for quotes and new bookings while retaining booked prices', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    $customer = Customer::create(['name' => 'CDI', 'contact' => 'Dispatch']);
    $zone = zoneCard(baseCents: 150000, perKmCents: 0, perKgCents: 0, maxKm: 41);
    $zone->update(['diesel_baseline_cents' => 4300]);
    $zone->brackets()->sole()->update(['diesel_step_cents' => 1400]);
    DieselPrice::create(['effective_on' => '2026-01-01', 'price_per_litre_cents' => 8000, 'currency' => 'PHP']);
    $this->artisan('cargo:seed-cdi-rates', ['--company' => $this->company->code])->assertSuccessful();

    $path = "/api/v1/pricing/customers/{$customer->id}";
    $selection = ['customer_id' => $customer->id, 'customer_rate_id' => $customer->rates()->sole()->id];
    $preview = fn () => $this->postJson('/api/v1/pricing/quote', ['distance_km' => 34, ...$selection]);
    $liveTotal = 150000 + (80 - 43) * 1400;
    $fixedTotal = 150000 + (60 - 43) * 1400;
    $previewAmount = 'data.fuel_preview.adjusted_base_cents.'.$selection['customer_rate_id'];

    $this->getJson("{$path}/rates")->assertOk()->assertJsonPath('data.fuel_preference.mode', 'live')
        ->assertJsonPath('data.fuel_preview.price_per_litre_cents', 8000)->assertJsonPath($previewAmount, $liveTotal);
    $preview()->assertOk()->assertJsonPath('data.cents', $liveTotal);
    $this->putJson("{$path}/fuel-preference", ['mode' => 'fixed'])
        ->assertUnprocessable()->assertJsonValidationErrors('price_per_litre_cents');
    $this->putJson("{$path}/fuel-preference", ['mode' => 'fixed', 'price_per_litre_cents' => 6000])
        ->assertOk()->assertJsonPath('data.price_per_litre_cents', 6000)
        ->assertJsonPath('data.fuel_preview.price_per_litre_cents', 6000)->assertJsonPath($previewAmount, $fixedTotal);
    $preview()->assertOk()->assertJsonPath('data.cents', $fixedTotal)->assertJsonPath('data.diesel.price_per_litre_cents', 6000);
    $trip = $this->postJson('/api/v1/trips', [
        ...$selection, 'origin' => 'Warehouse', 'destination' => 'Delivery', 'cargo' => 'Dry goods',
        'distance_total_m' => 34000, 'weight_kg' => 500, 'scheduled_at' => now()->addHours(3)->toIso8601String(),
    ])->assertCreated()->assertJsonPath('data.price_cents', $fixedTotal)->json('data.id');

    $this->putJson("{$path}/fuel-preference", ['mode' => 'none'])->assertOk()
        ->assertJsonPath('data.price_per_litre_cents', null)
        ->assertJsonPath('data.fuel_preview.price_per_litre_cents', null)->assertJsonPath($previewAmount, 150000);
    $preview()->assertOk()->assertJsonPath('data.cents', 150000)->assertJsonPath('data.diesel.price_per_litre_cents', null);
    $this->patchJson("/api/v1/trips/{$trip}", ['weight_kg' => 600])->assertOk()->assertJsonPath('data.price_cents', $fixedTotal);
    $this->postJson('/api/v1/pricing/quote', ['distance_km' => 34])->assertOk()->assertJsonPath('data.cents', $liveTotal);

    $flat = $customer->rates()->create(['label' => 'Fixed freight contract', 'amount_cents' => 99000]);
    $this->putJson("{$path}/fuel-preference", ['mode' => 'live'])->assertOk();
    $preview()->assertOk()->assertJsonPath('data.cents', $liveTotal);
    $this->postJson('/api/v1/pricing/quote', ['distance_km' => 34, ...$selection, 'customer_rate_id' => $flat->id])
        ->assertOk()->assertJsonPath('data.cents', 99000);
});

it('allows only a pricing manager to save a fuel preference within their company', function (): void {
    $administrator = User::factory()->create(['role' => Role::Administrator]);
    $customer = Customer::create(['name' => 'CDI', 'contact' => 'Dispatch']);
    $other = $this->makeCompany('Other freight operator');
    $foreign = $this->asCompany($other, fn () => Customer::create(['name' => 'CDI', 'contact' => 'Other dispatch']));
    $this->actingAs($administrator)
        ->putJson("/api/v1/pricing/customers/{$foreign->id}/fuel-preference", ['mode' => 'none'])
        ->assertNotFound();
    $this->actingAs(User::factory()->create(['role' => Role::Dispatcher]))
        ->putJson("/api/v1/pricing/customers/{$customer->id}/fuel-preference", ['mode' => 'none'])
        ->assertForbidden();
});

it('prices route fuel at workbook precision using only the selected customer’s preference', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    $customer = Customer::create(['name' => 'FastExpress', 'contact' => 'Dispatch']);
    $rate = $customer->rates()->make(['label' => 'Butuan · 4-wheeler', 'amount_cents' => 1_193_653]);
    $rate->forceFill(['route_fuel' => [
        'baseline_cents' => 6_000, 'source_base_pesos' => '11936.5268', 'round_trip_m' => 322_000, 'km_per_litre' => 7.5,
    ]])->save();
    $otherCustomer = Customer::create(['name' => 'Another customer', 'contact' => 'Dispatch']);
    $otherRate = $otherCustomer->rates()->create(['label' => 'Butuan · 4-wheeler', 'amount_cents' => 1_200_000]);
    DieselPrice::create(['effective_on' => '2026-01-01', 'price_per_litre_cents' => 9500, 'currency' => 'PHP']);
    $zone = zoneCard(maxKm: 201);
    $zone->update(['min_km' => 100]);
    $zone->brackets()->update(['driver_salary_cents' => 80_000, 'helper_salary_cents' => 50_000, 'allowance_cents' => 10_000]);
    $makeCrew = fn (int $number, string $role): Driver => Driver::create([
        'name' => "Crew {$number}", 'role' => $role, 'licence_no' => "F01-00-00000{$number}",
        'licence_expiry' => '2029-08-31', 'status' => 'available',
    ]);
    $driver = $makeCrew(1, 'driver');
    $helpers = [$makeCrew(2, 'helper')->id, $makeCrew(3, 'helper')->id];

    $selection = ['customer_id' => $customer->id, 'customer_rate_id' => $rate->id];
    $path = "/api/v1/pricing/customers/{$customer->id}";
    $quote = fn () => $this->postJson('/api/v1/pricing/quote', [...$selection, 'distance_km' => 180]);
    $preview = 'data.fuel_preview.adjusted_base_cents.'.$rate->id;
    $this->getJson("{$path}/rates")->assertOk()
        ->assertJsonPath('data.rates.0.route_fuel.round_trip_m', 322_000)
        ->assertJsonPath('data.rates.0.route_fuel.km_per_litre', 7.5)
        ->assertJsonPath($preview, 1_343_919);
    $quote()->assertOk()->assertJsonPath('data.cents', 1_343_919)
        ->assertJsonPath('data.fuel_rule', 'route')->assertJsonPath('data.fuel_surcharge_cents', 150_266);
    $this->postJson('/api/v1/pricing/quote', $selection)->assertOk()
        ->assertJsonPath('data.cents', 1_343_919)
        ->assertJsonPath('data.crew_defaults.driver_salary_cents', 80_000)
        ->assertJsonPath('data.crew_defaults.helper_salary_cents', 50_000)
        ->assertJsonPath('data.crew_defaults.allowance_cents', 10_000);

    $this->putJson("{$path}/fuel-preference", ['mode' => 'fixed', 'price_per_litre_cents' => 9000])
        ->assertOk()->assertJsonPath($preview, 1_322_453);
    $trip = $this->postJson('/api/v1/trips', [
        ...$selection, 'origin' => 'Cagayan warehouse', 'destination' => 'Butuan', 'cargo' => 'Dry goods',
        'driver_id' => $driver->id, 'helper_ids' => $helpers, 'driver_salary_cents' => 0,
        'weight_kg' => 500, 'scheduled_at' => now()->addHours(3)->toIso8601String(),
    ])->assertCreated()->assertJsonPath('data.price_cents', 1_322_453)
        ->assertJsonPath('data.driver_salary_cents', 0)
        ->assertJsonPath('data.helper_salary_cents', 100_000)
        ->assertJsonPath('data.allowance_cents', 10_000)
        ->assertJsonPath('data.distance_total_m', 0)->json('data.id');
    expect(Trip::findOrFail($trip)->fuel_surcharge_cents)->toBe(128_800)
        ->and(Trip::findOrFail($trip)->diesel_price_cents)->toBe(9000);

    $this->putJson("{$path}/fuel-preference", ['mode' => 'fixed', 'price_per_litre_cents' => 5900])->assertOk();
    $quote()->assertOk()->assertJsonPath('data.cents', 1_193_653)->assertJsonPath('data.fuel_surcharge_cents', 0);
    $this->putJson("{$path}/fuel-preference", ['mode' => 'none'])->assertOk()->assertJsonPath($preview, 1_193_653);
    $quote()->assertOk()->assertJsonPath('data.cents', 1_193_653)->assertJsonPath('data.diesel.price_per_litre_cents', null);
    $this->patchJson("/api/v1/trips/{$trip}", ['weight_kg' => 600])->assertOk()->assertJsonPath('data.price_cents', 1_322_453);
    $booked = app(PricingService::class)->breakdown(Trip::findOrFail($trip));
    expect($booked->fuelSurchargeCents)->toBe(128_800)->and($booked->dieselCents)->toBe(9000);
    $this->postJson('/api/v1/pricing/quote', ['customer_id' => $otherCustomer->id, 'customer_rate_id' => $otherRate->id])
        ->assertOk()->assertJsonPath('data.cents', 1_200_000);

    $cdi = Customer::create(['name' => 'CDI', 'contact' => 'Dispatch']);
    $this->artisan('cargo:seed-cdi-rates', ['--company' => $this->company->code])->assertSuccessful();
    $cdiRate = $cdi->rates()->sole();
    $this->postJson('/api/v1/pricing/quote', [
        'customer_id' => $cdi->id, 'customer_rate_id' => $cdiRate->id, 'distance_km' => 180,
    ])->assertOk()
        ->assertJsonPath('data.crew_defaults.driver_salary_cents', 80_000)
        ->assertJsonPath('data.crew_defaults.helper_salary_cents', 50_000)
        ->assertJsonPath('data.crew_defaults.allowance_cents', 10_000);
    $quote()->assertOk()->assertJsonPath('data.cents', 1_193_653)
        ->assertJsonPath('data.crew_defaults.driver_salary_cents', null)
        ->assertJsonPath('data.crew_defaults.helper_salary_cents', null)
        ->assertJsonPath('data.crew_defaults.allowance_cents', null);
    $this->postJson('/api/v1/trips', [
        ...$selection, 'origin' => 'Cagayan warehouse', 'destination' => 'Butuan', 'cargo' => 'Dry goods',
        'driver_id' => $driver->id, 'helper_ids' => $helpers,
        'weight_kg' => 500, 'scheduled_at' => now()->addHours(3)->toIso8601String(),
    ])->assertCreated()->assertJsonPath('data.price_cents', 1_193_653)
        ->assertJsonPath('data.driver_salary_cents', null)
        ->assertJsonPath('data.helper_salary_cents', null)
        ->assertJsonPath('data.allowance_cents', null);

    $eisenlink = Customer::create(['name' => 'Eisenlink', 'contact' => 'Dispatch']);
    $defaultFare = $this->postJson('/api/v1/pricing/quote', ['distance_km' => 180])->assertOk()->json('data.cents');
    $this->postJson('/api/v1/pricing/quote', ['customer_id' => $eisenlink->id, 'distance_km' => 180])
        ->assertOk()->assertJsonPath('data.cents', $defaultFare)
        ->assertJsonPath('data.crew_defaults.driver_salary_cents', null)
        ->assertJsonPath('data.crew_defaults.helper_salary_cents', null);
    $this->postJson('/api/v1/trips', [
        'customer_id' => $eisenlink->id, 'origin' => 'Cagayan warehouse', 'destination' => 'Butuan',
        'cargo' => 'Dry goods', 'distance_total_m' => 180_000, 'weight_kg' => 0,
        'driver_id' => $driver->id, 'helper_ids' => $helpers, 'scheduled_at' => now()->addHours(3)->toIso8601String(),
    ])->assertCreated()->assertJsonPath('data.price_cents', $defaultFare)
        ->assertJsonPath('data.driver_salary_cents', null)
        ->assertJsonPath('data.helper_salary_cents', null);
});
