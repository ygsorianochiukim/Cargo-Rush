<?php

declare(strict_types=1);

use App\Domain\Customer\Models\Customer;
use App\Domain\Identity\Models\User;
use App\Domain\Pricing\Models\DieselPrice;
use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Shared\Enums\Role;

beforeEach(function (): void {
    config(['cargo.customer_pricing_enabled' => true]);
});

it('copies only the selected company’s active bands into the CDI card and safely refreshes the same rows', function (): void {
    $customer = Customer::create(['name' => 'Convenience Distribution Inc. (CDI) - CDO', 'contact' => 'Dispatch']);
    $unrelated = Customer::create(['name' => 'Another customer', 'contact' => 'Dispatch']);
    $manual = $customer->rates()->create(['label' => 'Separate contract', 'amount_cents' => 100000]);
    $zone = zoneCard();
    $bracket = $zone->brackets()->sole();
    PricingZone::create(['code' => 'OLD', 'name' => 'Retired', 'min_km' => 0, 'status' => 'inactive']);
    $other = $this->makeCompany('Other operator');
    $foreign = $this->asCompany($other, function () {
        zoneCard(300000);

        return Customer::create(['name' => 'CDI', 'contact' => 'Other dispatch']);
    });
    $args = ['--company' => $this->company->code, '--customer' => $customer->id];

    $this->artisan('cargo:seed-cdi-rates', [...$args, '--dry-run' => true])->assertSuccessful();
    expect($customer->rates()->count())->toBe(1);
    $this->artisan('cargo:seed-cdi-rates', $args)->assertSuccessful();
    $import = $customer->rates()->whereNotNull('source_bracket_id')->sole();
    expect($import->zone_rate['band'])->toMatchArray(['code' => 'ALL', 'min_km' => 0]);
    expect($import->zone_rate['bracket'])->toMatchArray(['per_km_cents' => 3500, 'per_kg_cents' => 200]);

    $bracket->update(['base_cents' => 175000]);
    $this->artisan('cargo:seed-cdi-rates', $args)->assertSuccessful();
    expect($customer->rates()->count())->toBe(2)
        ->and($import->refresh()->amount_cents)->toBe(175000)
        ->and($manual->refresh()->amount_cents)->toBe(100000)
        ->and($unrelated->rates()->count())->toBe(0);

    $this->artisan('cargo:seed-cdi-rates', [...$args, '--customer' => $foreign->id])->assertFailed();
    $this->asCompany($other, fn () => expect($foreign->rates()->count())->toBe(0));
});

it('preserves distance, weight and diesel arithmetic in a CDI quote and booking', function (): void {
    $administrator = User::factory()->create(['role' => Role::Administrator]);
    $this->actingAs($administrator);
    $customer = Customer::create(['name' => 'CDI', 'contact' => 'Dispatch']);
    $zone = zoneCard(maxKm: 41);
    $zone->update(['diesel_baseline_cents' => 4300]);
    $zone->brackets()->sole()->update(['diesel_step_cents' => 1400]);
    DieselPrice::create(['effective_on' => '2026-01-01', 'price_per_litre_cents' => 8000, 'currency' => 'PHP']);

    $this->artisan('cargo:seed-cdi-rates', ['--company' => $this->company->code])->assertSuccessful();
    $rate = $customer->rates()->sole();
    $price = 150000 + 34 * 3500 + 500 * 200 + (80 - 43) * 1400;
    $query = ['distance_km' => 34, 'weight_kg' => 500];
    $selection = ['customer_id' => $customer->id, 'customer_rate_id' => $rate->id];

    $this->getJson("/api/v1/pricing/customers/{$customer->id}/rates")->assertOk()
        ->assertJsonPath('data.rates.0.zoned', true)
        ->assertJsonPath('data.rates.0.zone.code', 'ALL')
        ->assertJsonPath('data.rates.0.zone.band', '0 – 40 km')
        ->assertJsonPath('data.rates.0.amount_cents', 150000);
    $this->postJson('/api/v1/pricing/quote', $query)->assertOk()->assertJsonPath('data.cents', $price);
    $this->postJson('/api/v1/pricing/quote', [...$query, 'customer_id' => $customer->id])
        ->assertOk()->assertJsonPath('data.cents', $price)->assertJsonPath('data.customer_rate_id', $rate->id);
    $this->postJson('/api/v1/pricing/quote', [...$query, 'customer_id' => $customer->id, 'distance_km' => 41])
        ->assertOk()->assertJsonPath('data.cents', null)->assertJsonPath('data.customer_rate_id', null);
    $this->postJson('/api/v1/pricing/quote', [...$query, ...$selection])
        ->assertOk()->assertJsonPath('data.cents', $price);
    $this->postJson('/api/v1/pricing/quote', [...$query, ...$selection, 'distance_km' => 41])
        ->assertOk()->assertJsonPath('data.cents', null);

    $trip = $this->postJson('/api/v1/trips', [
        ...$selection, 'origin' => 'Warehouse', 'destination' => 'Delivery', 'cargo' => 'Dry goods',
        'distance_total_m' => 34000, 'weight_kg' => 500, 'scheduled_at' => now()->addHours(3)->toIso8601String(),
    ])->assertCreated()->assertJsonPath('data.price_cents', $price)
        ->assertJsonPath('data.customer_rate_id', $rate->id)->json('data.id');

    $zone->brackets()->sole()->update([
        'base_cents' => 200000, 'driver_salary_cents' => 80_000, 'helper_salary_cents' => 50_000, 'allowance_cents' => 10_000,
    ]);
    $zone->update(['min_km' => 39]);
    $ratesPath = "/api/v1/pricing/customers/{$customer->id}/rates";
    $this->getJson($ratesPath)->assertOk()
        ->assertJsonPath('data.rates.0.crew_rates.driver_salary_cents', 80_000)
        ->assertJsonPath('data.rates.0.crew_rates.helper_salary_cents', 50_000)
        ->assertJsonPath('data.rates.0.crew_rates.allowance_cents', 10_000);
    $dispatcher = User::factory()->create(['role' => Role::Dispatcher]);
    $this->actingAs($dispatcher)->getJson($ratesPath)->assertOk()->assertJsonMissingPath('data.rates.0.crew_rates');
    $this->actingAs($administrator);
    $this->postJson('/api/v1/pricing/quote', [...$query, ...$selection])
        ->assertOk()->assertJsonPath('data.cents', $price)
        ->assertJsonPath('data.crew_defaults.driver_salary_cents', 80_000)
        ->assertJsonPath('data.crew_defaults.helper_salary_cents', 50_000)
        ->assertJsonPath('data.crew_defaults.allowance_cents', 10_000);
    $this->patchJson("/api/v1/trips/{$trip}", ['weight_kg' => 600])
        ->assertOk()->assertJsonPath('data.price_cents', $price);

    $rules = $rate->zone_rate;
    $rules['band']['min_km'] = 30;
    $rate->forceFill(['zone_rate' => $rules])->save();
    $priceAtZoneStart = 150000 + 30 * 3500 + 500 * 200 + (80 - 43) * 1400;
    $this->postJson('/api/v1/pricing/quote', ['customer_id' => $customer->id, 'weight_kg' => 500])
        ->assertOk()->assertJsonPath('data.cents', null);
    $this->postJson('/api/v1/pricing/quote', [...$selection, 'weight_kg' => 500])
        ->assertOk()->assertJsonPath('data.cents', $priceAtZoneStart)->assertJsonPath('data.km', 0);
    $this->postJson('/api/v1/trips', [
        ...$selection, 'origin' => 'Warehouse', 'destination' => 'Delivery', 'cargo' => 'Dry goods',
        'weight_kg' => 500, 'scheduled_at' => now()->addHours(3)->toIso8601String(),
    ])->assertCreated()->assertJsonPath('data.price_cents', $priceAtZoneStart)
        ->assertJsonPath('data.distance_total_m', 0);
});

it('restores transferred bands for the company editor, quotations and bookings while keeping customer rates', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    $cdi = Customer::create(['name' => 'CDI', 'contact' => 'Dispatch']);
    $other = Customer::create(['name' => 'FastExpress', 'contact' => 'Dispatch']);
    $express = $other->rates()->create(['label' => 'Butuan · 4-wheeler', 'amount_cents' => 495_000]);
    $zone = zoneCard();
    $bracket = $zone->brackets()->sole();
    $bracket->update(['driver_salary_cents' => 50_000, 'helper_salary_cents' => 40_000, 'allowance_cents' => 15_000]);
    $args = ['--company' => $this->company->code];
    $this->artisan('cargo:seed-cdi-rates', $args)->assertSuccessful();
    $previousImport = $cdi->rates()->sole();
    $rules = $previousImport->zone_rate;
    $rules['bracket'] = array_replace($rules['bracket'], $previousImport->cardCrewRates());
    $rules['transferred'] = true;
    $previousImport->forceFill(['amount_cents' => 175_000, 'zone_rate' => $rules])->saveOrFail();
    $quote = fn (array $extra = []) => $this->postJson('/api/v1/pricing/quote', ['distance_km' => 34, ...$extra]);
    $originalQuote = $quote()->assertOk()->json('data.cents');
    $booking = [
        'origin' => 'Warehouse', 'destination' => 'Butuan', 'cargo' => 'Dry goods', 'distance_total_m' => 34_000,
        'weight_kg' => 0, 'scheduled_at' => now()->addHours(3)->toIso8601String(),
    ];
    $previousTrip = $this->postJson('/api/v1/trips', $booking)->assertCreated()->json('data.id');

    $zone->forceFill(['transferred_to_customer_id' => $cdi->id])->saveOrFail();
    $migration = require database_path('migrations/2026_12_17_002300_restore_company_pricing_bands.php');
    $migration->up();
    $migration->up();
    $this->artisan('cargo:seed-cdi-rates', $args)->assertSuccessful();

    expect($zone->refresh()->transferred_to_customer_id)->toBeNull()
        ->and($cdi->rates()->sole()->id)->toBe($previousImport->id)
        ->and($previousImport->refresh()->amount_cents)->toBe(175_000);

    $this->getJson('/api/v1/pricing/zones')->assertOk()->assertJsonPath('data.0.id', $zone->id);
    $this->patchJson("/api/v1/pricing/zones/{$zone->id}", ['name' => 'Shared company band'])
        ->assertOk()->assertJsonPath('data.name', 'Shared company band');
    $quote(['pricing_zone_id' => $zone->id])->assertOk()->assertJsonPath('data.cents', $originalQuote);
    $this->postJson('/api/v1/trips', $booking)->assertCreated()->assertJsonPath('data.price_cents', $originalQuote);
    $this->postJson('/api/v1/trips', [...$booking, 'pricing_zone_id' => $zone->id])
        ->assertCreated()->assertJsonPath('data.price_cents', $originalQuote);
    $this->patchJson("/api/v1/trips/{$previousTrip}", ['weight_kg' => 0])
        ->assertOk()->assertJsonPath('data.price_cents', $originalQuote);

    $path = "/api/v1/pricing/customers/{$cdi->id}/rates";
    $this->getJson($path)->assertOk()->assertJsonPath('data.rates.0.transferred_band', true)
        ->assertJsonPath('data.rates.0.crew_rates.helper_salary_cents', 40_000);
    $this->putJson("{$path}/{$previousImport->id}", [
        'label' => $previousImport->label, 'amount_cents' => 175_000,
        'crew_rates' => ['helper_salary_cents' => 45_000, 'driver_salary_cents' => null],
    ])->assertOk()->assertJsonPath('data.crew_rates.helper_salary_cents', 45_000);
    $quote(['customer_id' => $cdi->id])->assertOk()
        ->assertJsonPath('data.customer_rate_id', $previousImport->id)
        ->assertJsonPath('data.crew_defaults.driver_salary_cents', null)
        ->assertJsonPath('data.crew_defaults.helper_salary_cents', 45_000)
        ->assertJsonPath('data.crew_defaults.allowance_cents', 15_000);
    $quote(['customer_id' => $other->id])->assertOk()
        ->assertJsonPath('data.customer_rate_id', $express->id)
        ->assertJsonPath('data.cents', 495_000);
    expect($bracket->refresh()->helper_salary_cents)->toBe(40_000);
});
