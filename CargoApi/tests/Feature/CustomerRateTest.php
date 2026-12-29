<?php

declare(strict_types=1);

use App\Domain\Customer\Models\Customer;
use App\Domain\Driver\Models\Driver;
use App\Domain\Identity\Models\User;
use App\Domain\Pricing\Models\DieselPrice;
use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Shared\Enums\Role;

beforeEach(function (): void {
    config(['cargo.customer_pricing_enabled' => true]);
});

it('keeps CDI named cards separate and books the rate explicitly selected from a card', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    $cdi = Customer::create(['name' => 'Convenience Distribution Inc. (CDI) - CDO', 'contact' => 'Dispatch']);
    $other = Customer::create(['name' => 'Safeexpress', 'contact' => 'Dispatch']);
    $url = "/api/v1/pricing/customers/{$cdi->id}/rates";
    $card = $this->postJson("$url/cards", ['name' => 'Refrigerated'])->assertCreated()->json('data.id');
    $this->postJson("$url/cards", ['name' => 'refrigerated'])->assertUnprocessable();
    $this->postJson("$url/cards", ['name' => 'Dry goods'])->assertCreated();
    $rate = ['label' => 'City delivery', 'amount_cents' => 450000, 'rate_card_id' => $card];
    $id = $this->postJson($url, $rate)->assertCreated()->json('data.id');
    $this->getJson($url)->assertOk()->assertJsonCount(0, 'data.rates')->assertJsonPath('data.uses_company_zones', true)
        ->assertJsonPath('data.named_cards.0.name', 'Dry goods')->assertJsonCount(0, 'data.named_cards.0.rates')
        ->assertJsonPath('data.named_cards.1.rates.0.id', $id);
    $this->get("$url/rate-card.pdf?card_id=$card")->assertOk()->assertDownload('cargorush-cdi-refrigerated-trucking-rate-card.pdf');
    $quote = ['customer_id' => $cdi->id, 'customer_rate_id' => $id, 'distance_km' => 15];
    $this->postJson('/api/v1/pricing/quote', $quote)->assertOk()->assertJsonPath('data.cents', 450000);
    $this->postJson("/api/v1/pricing/customers/{$other->id}/rates", $rate)->assertNotFound();
    $this->postJson("/api/v1/pricing/customers/{$other->id}/rates/cards", ['name' => 'Other'])->assertNotFound();
    $this->putJson("$url/$id", ['label' => 'Updated city rate', 'amount_cents' => 475000])->assertOk();
    $this->getJson($url)->assertOk()->assertJsonPath('data.named_cards.1.rates.0.amount_cents', 475000);
    $this->postJson('/api/v1/trips', [
        'customer_id' => $cdi->id, 'customer_rate_id' => $id, 'origin' => 'CDO', 'destination' => 'Iligan',
        'cargo' => 'Boxes', 'weight_kg' => 100, 'scheduled_at' => now()->addDay()->toIso8601String(),
    ])->assertCreated()->assertJsonPath('data.customer_rate_id', $id)->assertJsonPath('data.price_cents', 475000);
});

it('adds independent CDI bands to both cards and quotes the selected distance rate', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    $cdi = Customer::create(['name' => 'Convenience Distribution Inc. (CDI) - CDO', 'contact' => 'Dispatch']);
    $other = Customer::create(['name' => 'Safeexpress', 'contact' => 'Dispatch']);
    $url = "/api/v1/pricing/customers/{$cdi->id}/rates";
    $card = $this->postJson("$url/cards", ['name' => 'Card 2'])->assertCreated()->json('data.id');
    $rate = [
        'label' => 'Local fleet', 'amount_cents' => 300000,
        'band' => ['code' => 'a1', 'min_km' => 0, 'max_km' => 40],
        'band_pricing' => ['per_km_cents' => 100, 'per_kg_cents' => 0, 'minimum_cents' => 0,
            'diesel_step_cents' => 1400, 'diesel_baseline_cents' => 8200],
        'crew_rates' => ['driver_salary_cents' => 50000, 'helper_salary_cents' => 40000, 'allowance_cents' => null],
    ];
    $this->postJson("/api/v1/pricing/customers/{$other->id}/rates", $rate)->assertNotFound();
    $default = $this->postJson($url, $rate)->assertCreated()->assertJsonPath('data.zone.code', 'A1')
        ->assertJsonPath('data.zone.max_km', 40)->json('data.id');
    $this->postJson("$url/cards/$card/copy-default-bands")->assertOk()->assertJsonPath('data.added', 1);
    $this->postJson("$url/cards/$card/copy-default-bands")->assertUnprocessable();
    $copy = $this->getJson($url)->assertOk()->assertJsonCount(1, 'data.rates')
        ->assertJsonPath('data.named_cards.0.rates.0.crew_rates.driver_salary_cents', 50000)
        ->assertJsonPath('data.named_cards.0.rates.0.band_pricing.diesel_step_cents', 1400)
        ->json('data.named_cards.0.rates.0.id');
    expect($copy)->not->toBe($default);
    $this->putJson("$url/$copy", ['label' => 'Adjusted', 'amount_cents' => 420000])->assertOk();
    $this->postJson($url, [...$rate, 'rate_card_id' => $card])->assertUnprocessable();
    $second = [...$rate, 'rate_card_id' => $card, 'band' => ['code' => 'B', 'min_km' => 41, 'max_km' => null]];
    $this->postJson($url, [...$second, 'band' => [...$second['band'], 'max_km' => 40]])->assertUnprocessable();
    $id = $this->postJson($url, $second)->assertCreated()->assertJsonPath('data.zone.band', '41 km and beyond')->json('data.id');
    $this->getJson($url)->assertOk()->assertJsonPath('data.rates.0.amount_cents', 300000)
        ->assertJsonCount(2, 'data.named_cards.0.rates')
        ->assertJsonPath("data.named_cards.0.fuel_preview.adjusted_base_cents.$copy", 420000);
    $this->get("$url/rate-card.pdf?card_id=$card")->assertOk()->assertDownload();
    $this->postJson('/api/v1/pricing/quote', ['customer_id' => $cdi->id, 'distance_km' => 40])
        ->assertOk()->assertJsonPath('data.customer_rate_id', $default)->assertJsonPath('data.cents', 304000);
    $this->postJson('/api/v1/pricing/quote', ['customer_id' => $cdi->id, 'customer_rate_id' => $id, 'distance_km' => 50])
        ->assertOk()->assertJsonPath('data.cents', 305000);
    $this->postJson('/api/v1/trips', [
        'customer_id' => $cdi->id, 'customer_rate_id' => $id, 'origin' => 'CDO', 'destination' => 'Iligan',
        'cargo' => 'Boxes', 'weight_kg' => 100, 'distance_total_m' => 50000, 'scheduled_at' => now()->addDay()->toIso8601String(),
    ])->assertCreated()->assertJsonPath('data.customer_rate_id', $id)->assertJsonPath('data.price_cents', 305000);
    $this->deleteJson("$url/$copy")->assertNoContent();
    $this->deleteJson("$url/$default")->assertUnprocessable();
});

it('saves and clears the Safeexpress demurrage fee separately from CDI pricing', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    $safe = Customer::create(['name' => 'Safe Express', 'contact' => 'Dispatch']);
    $cdi = Customer::create(['name' => 'Convenience Distribution Inc. (CDI) - CDO', 'contact' => 'Dispatch']);
    $path = fn ($customer) => "/api/v1/pricing/customers/{$customer->id}";
    $fee = ['demurrage_hourly_cents' => 12550];
    $this->getJson($path($safe).'/rates')->assertOk()->assertJsonPath('data.demurrage_hourly_cents', null);
    $this->putJson($path($safe).'/demurrage-fee', $fee)->assertOk()->assertJsonPath('data.demurrage_hourly_cents', 12550);
    $this->getJson($path($safe).'/rates')->assertOk()->assertJsonPath('data.demurrage_hourly_cents', 12550);
    $this->putJson($path($safe).'/demurrage-fee', ['demurrage_hourly_cents' => -1])->assertUnprocessable();
    $this->putJson($path($cdi).'/demurrage-fee', $fee)->assertNotFound();
    $this->getJson($path($cdi).'/rates')->assertOk()->assertJsonMissingPath('data.demurrage_hourly_cents');
    $this->putJson($path($safe).'/demurrage-fee', ['demurrage_hourly_cents' => null])->assertOk()->assertJsonPath('data.demurrage_hourly_cents', null);
});

it('loads the Safeexpress workbook routes and books them using the same diesel index as CDI', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    zoneCard();
    $cdi = Customer::create(['name' => 'Convenience Distribution Inc. (CDI) - CDO', 'contact' => 'Dispatch']);
    DieselPrice::create(['effective_on' => '2026-01-01', 'price_per_litre_cents' => 8000, 'currency' => 'PHP']);
    $ratesUrl = fn (Customer $customer): string => "/api/v1/pricing/customers/{$customer->id}/rates";
    $cdiRates = $this->getJson($ratesUrl($cdi))->assertOk()->json('data');
    expect($cdiRates['trip_origin'])->toBeNull();
    $cdiQuote = fn () => $this->postJson('/api/v1/pricing/quote', [
        'customer_id' => $cdi->id, 'distance_km' => 34, 'weight_kg' => 500,
    ])->assertOk()->json('data');
    $originalCdiPrice = $cdiQuote();

    $import = fn () => $this->artisan('cargo:load-safeexpress-rates', ['--company' => $this->company->code])->assertSuccessful();
    $import();
    $import();
    $safeexpress = Customer::query()->where('name', 'Safeexpress')->sole();
    $butuan = $safeexpress->rates()->where('label', 'BUTUAN · 4-wheeler')->sole();
    $this->getJson($ratesUrl($safeexpress))->assertOk()->assertJsonCount(117, 'data.rates')
        ->assertJsonPath('data.trip_origin', ['place' => 'N&G Industrial', 'lat' => 8.47596, 'lng' => 124.72260])
        ->assertJsonPath('data.fuel_preference.mode', 'live')
        ->assertJsonPath('data.fuel_preview.price_per_litre_cents', 8000)
        ->assertJsonPath("data.fuel_preview.adjusted_base_cents.{$butuan->id}", 1_279_519)
        ->assertJsonFragment(['id' => $butuan->id, 'amount_cents' => 1_193_653, 'route_fuel' => [
            'origin' => 'Cagayan Warehouse', 'round_trip_m' => 322000, 'km_per_litre' => 7.5, 'baseline_cents' => 6000,
        ]]);
    $this->getJson($ratesUrl($cdi))->assertOk()->assertJsonPath('data', $cdiRates);
    expect($cdiQuote())->toBe($originalCdiPrice);

    $trip = [
        'origin' => 'N&G Industrial', 'origin_lat' => 8.47596, 'origin_lng' => 124.72260,
        'destination' => 'BUTUAN', 'cargo' => 'Dry goods',
        'weight_kg' => 500, 'scheduled_at' => now()->addHours(2)->toIso8601String(), 'customer_rate_id' => $butuan->id,
    ];
    $this->postJson('/api/v1/trips', [...$trip, 'customer_id' => $cdi->id])
        ->assertUnprocessable()->assertJsonValidationErrors('customer_rate_id');
    $this->postJson('/api/v1/trips', [...$trip, 'customer_id' => $safeexpress->id, 'destination' => 'CAGAYAN'])
        ->assertUnprocessable()->assertJsonValidationErrors('destination');
    $this->postJson('/api/v1/trips', [...$trip, 'customer_id' => $safeexpress->id, 'origin' => 'Old warehouse'])
        ->assertCreated()
        ->assertJsonPath('data.destination', 'BUTUAN')
        ->assertJsonPath('data.origin', 'N&G Industrial')
        ->assertJsonPath('data.origin_lat', 8.47596)
        ->assertJsonPath('data.origin_lng', 124.72260)
        ->assertJsonPath('data.price_cents', 1_279_519)
        ->assertJsonPath('data.customer_rate_id', $butuan->id)
        ->assertJsonPath('data.customer_rate_label', 'BUTUAN · 4-wheeler')
        ->assertJsonPath('data.pricing_zone_id', null);
});

it('keeps Safeexpress crew pay on one truck route and applies it only to new bookings', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    $this->artisan('cargo:load-safeexpress-rates', ['--company' => $this->company->code])->assertSuccessful();
    $customer = Customer::where('name', 'Safeexpress')->sole();
    $rate = $customer->rates()->where('label', 'AURORA · AUV')->sole();
    $fuel = $rate->route_fuel;
    DieselPrice::create(['effective_on' => '2026-01-01', 'price_per_litre_cents' => 8000, 'currency' => 'PHP']);
    $path = "/api/v1/pricing/customers/{$customer->id}/rates";
    $selection = ['customer_id' => $customer->id, 'customer_rate_id' => $rate->id];
    $quote = fn () => $this->postJson('/api/v1/pricing/quote', $selection)->assertOk();
    $fare = $quote()->json('data.cents');
    $save = fn (array $crew) => $this->putJson("{$path}/{$rate->id}", [
        ...$rate->only(['label', 'amount_cents', 'notes']), 'crew_rates' => $crew,
    ]);
    $save(['driver_salary_cents' => -1])->assertUnprocessable()->assertJsonValidationErrors('crew_rates.driver_salary_cents');
    $crew = ['driver_salary_cents' => 82_550, 'helper_salary_cents' => 45_000, 'allowance_cents' => 15_000];
    $save($crew)->assertOk()->assertJsonPath('data.crew_rates', $crew);
    $this->getJson($path)->assertOk()->assertJsonPath('data.can_edit_route_crew', true)
        ->assertJsonFragment(['id' => $rate->id, 'crew_rates' => $crew]);
    expect(collect($rate->refresh()->route_fuel)->except('crew_rates')->all())->toEqual($fuel);
    foreach (['AURORA · 4-wheeler', 'BUTUAN · AUV'] as $label) {
        expect($customer->rates()->where('label', $label)->sole()->route_fuel)->not->toHaveKey('crew_rates');
    }
    $quote()->assertJsonPath('data.cents', $fare)->assertJsonPath('data.crew_defaults', $crew);
    $person = fn (int $n, string $role) => Driver::create([
        'name' => "Crew {$n}", 'role' => $role, 'licence_no' => "F01-00-00000{$n}",
        'licence_expiry' => '2029-08-31', 'status' => 'available',
    ])->id;
    $trip = $this->postJson('/api/v1/trips', [
        ...$selection, 'origin' => 'N&G Industrial', 'destination' => 'AURORA', 'cargo' => 'Dry goods',
        'driver_id' => $person(1, 'driver'), 'helper_ids' => [$person(2, 'helper'), $person(3, 'helper')],
        'weight_kg' => 500, 'scheduled_at' => now()->addHours(3)->toIso8601String(),
    ])->assertCreated()->assertJsonPath('data.price_cents', $fare)
        ->assertJsonPath('data.driver_salary_cents', 82_550)->assertJsonPath('data.helper_salary_cents', 90_000)
        ->assertJsonPath('data.allowance_cents', 15_000)->json('data.id');

    $save(['helper_salary_cents' => null, 'allowance_cents' => 0])->assertOk();
    $quote()->assertJsonPath('data.crew_defaults.driver_salary_cents', 82_550)
        ->assertJsonPath('data.crew_defaults.helper_salary_cents', null)->assertJsonPath('data.crew_defaults.allowance_cents', 0);
    $this->getJson("/api/v1/trips/{$trip}")->assertOk()->assertJsonPath('data.helper_salary_cents', 90_000)
        ->assertJsonPath('data.allowance_cents', 15_000);
    $this->actingAs(User::factory()->create(['role' => Role::Dispatcher]));
    $this->getJson($path)->assertOk()->assertJsonPath('data.can_edit_route_crew', false)
        ->assertJsonMissingPath('data.rates.0.crew_rates')->assertJsonMissingPath('data.rates.0.route_fuel.crew_rates');
    $save($crew)->assertForbidden();
});

it('requires a contract rate for a new trip once the selected customer has rates', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    zoneCard();
    $customer = Customer::create(['name' => 'North Retail', 'contact' => 'North dispatch']);
    $second = Customer::create(['name' => 'South Retail', 'contact' => 'South dispatch']);
    $path = "/api/v1/pricing/customers/{$customer->id}/rates";
    $quote = fn () => $this->postJson('/api/v1/pricing/quote', ['distance_km' => 34, 'weight_kg' => 500]);
    $defaultCents = $quote()->assertOk()->json('data.cents');
    expect($defaultCents)->toBeGreaterThan(0);

    $this->getJson($path)->assertOk()->assertJsonCount(0, 'data.rates')
        ->assertJsonPath('data.uses_eisenlink_default', false)->assertJsonPath('data.uses_company_zones', false);
    $this->postJson($path, ['label' => 'CDO to Butuan', 'amount_cents' => -1])
        ->assertUnprocessable()->assertJsonValidationErrors('amount_cents');
    $rate = $this->postJson($path, ['label' => 'CDO to Butuan · 28 CBM', 'amount_cents' => 480_125, 'notes' => 'Per trip'])
        ->assertCreated()->assertJsonPath('data.amount_cents', 480_125)->json('data.id');
    $this->getJson($path)->assertOk()->assertJsonPath('data.rates.0.id', $rate)->assertJsonPath('data.rates.0.notes', 'Per trip');
    $this->getJson("/api/v1/pricing/customers/{$second->id}/rates")->assertOk()->assertJsonCount(0, 'data.rates');
    $this->putJson("/api/v1/pricing/customers/{$second->id}/rates/{$rate}", ['label' => 'Wrong customer', 'amount_cents' => 100])
        ->assertNotFound();
    $this->putJson("{$path}/{$rate}", ['label' => 'CDO to Butuan', 'amount_cents' => 495_000])
        ->assertOk()->assertJsonPath('data.amount_cents', 495_000)->assertJsonPath('data.notes', null);

    $autoQuote = fn (Customer $account) => $this->postJson('/api/v1/pricing/quote', [
        'customer_id' => $account->id, 'distance_km' => 34, 'weight_kg' => 500,
    ]);
    $autoQuote($customer)->assertOk()->assertJsonPath('data.customer_rate_id', $rate)->assertJsonPath('data.cents', 495_000);
    $autoQuote($second)->assertOk()->assertJsonPath('data.customer_rate_id', null)->assertJsonPath('data.cents', $defaultCents);
    $secondRate = $customer->rates()->create(['label' => 'Another flat rate', 'amount_cents' => 500_000]);
    $autoQuote($customer)->assertOk()->assertJsonPath('data.customer_rate_id', null)->assertJsonPath('data.cents', null)
        ->assertJsonPath('data.reason', 'This card has multiple fixed rates. Choose a rate for this trip.');
    $this->postJson('/api/v1/pricing/quote', ['customer_id' => $customer->id, 'customer_rate_id' => $secondRate->id])
        ->assertOk()->assertJsonPath('data.customer_rate_id', $secondRate->id)->assertJsonPath('data.cents', 500_000);
    $secondRate->delete();

    $quote()->assertOk()->assertJsonPath('data.cents', $defaultCents);
    $booking = [
        'customer_id' => $customer->id,
        'origin' => 'Warehouse', 'destination' => 'Butuan', 'cargo' => 'Dry goods', 'distance_total_m' => 34_000,
        'weight_kg' => 500, 'scheduled_at' => now()->addHours(3)->toIso8601String(),
    ];
    $this->postJson('/api/v1/trips', $booking)->assertUnprocessable()->assertJsonValidationErrors('customer_rate_id');
    $this->postJson('/api/v1/trips', [...$booking, 'price_cents' => 485_000])
        ->assertUnprocessable()->assertJsonValidationErrors('customer_rate_id');
    $trip = $this->postJson('/api/v1/trips', [...$booking, 'customer_id' => $second->id])
        ->assertCreated()->assertJsonPath('data.price_cents', $defaultCents)->json('data.id');
    $this->patchJson("/api/v1/trips/{$trip}", ['customer_id' => $customer->id])
        ->assertUnprocessable()->assertJsonValidationErrors('customer_rate_id');
    $this->patchJson("/api/v1/trips/{$trip}", ['customer_id' => $customer->id, 'customer_rate_id' => $rate])
        ->assertOk()->assertJsonPath('data.price_cents', 495_000);

    $this->deleteJson("{$path}/{$rate}")->assertNoContent();
    $this->getJson($path)->assertOk()->assertJsonCount(0, 'data.rates');

    $eisenlink = Customer::create(['name' => 'Eisenlink', 'contact' => 'Dispatch']);
    $this->getJson("/api/v1/pricing/customers/{$eisenlink->id}/rates")->assertOk()
        ->assertJsonPath('data.uses_eisenlink_default', true);
    $this->postJson('/api/v1/trips', [...$booking, 'customer_id' => $eisenlink->id])
        ->assertCreated()->assertJsonPath('data.price_cents', $defaultCents);
});

it('uses company zones for CDI CDO until a customer rate is active', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    $zone = zoneCard();
    $cdi = Customer::create(['name' => 'Convenience Distribution Inc. (CDI) - CDO', 'contact' => 'Dispatch']);
    $path = "/api/v1/pricing/customers/{$cdi->id}/rates";

    $this->getJson($path)->assertOk()->assertJsonCount(0, 'data.rates')
        ->assertJsonPath('data.uses_company_zones', true);

    $selection = ['customer_id' => $cdi->id, 'pricing_zone_id' => $zone->id, 'weight_kg' => 500];
    $quote = $this->postJson('/api/v1/pricing/quote', [...$selection, 'distance_km' => 34])->assertOk()
        ->assertJsonPath('data.zone.id', $zone->id)->assertJsonPath('data.customer_rate_id', null);
    $this->postJson('/api/v1/trips', [
        ...$selection, 'origin' => 'Warehouse', 'destination' => 'Butuan', 'cargo' => 'Dry goods',
        'distance_total_m' => 34_000, 'scheduled_at' => now()->addHours(3)->toIso8601String(),
    ])->assertCreated()->assertJsonPath('data.pricing_zone_id', $zone->id)
        ->assertJsonPath('data.zone_pinned', true)->assertJsonPath('data.price_cents', $quote->json('data.cents'));

    $this->postJson($path, ['label' => 'Contract rate', 'amount_cents' => 495_000])->assertCreated();
    $this->getJson($path)->assertOk()->assertJsonCount(1, 'data.rates')
        ->assertJsonPath('data.uses_company_zones', false);
});

it('edits a detached CDI rate without changing Safeexpress or the company bands', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    $zone = zoneCard(baseCents: 400_000, perKmCents: 0, perKgCents: 0);
    $zone->update(['code' => 'A1']);
    $bracket = $zone->brackets()->sole();
    $bracket->update(['driver_salary_cents' => 50_000]);
    $second = zoneCard(baseCents: 500_000, perKmCents: 0, perKgCents: 0);
    $second->update(['code' => 'A2', 'position' => 1]);
    $cdi = Customer::create(['name' => 'Convenience Distribution Inc. (CDI) - CDO', 'contact' => 'Dispatch']);
    $safeexpress = Customer::create(['name' => 'Safeexpress', 'contact' => 'Dispatch']);
    $safeRate = $safeexpress->rates()->create(['label' => 'BUTUAN · 4-wheeler', 'amount_cents' => 1_193_653]);
    $cdiPath = "/api/v1/pricing/customers/{$cdi->id}/rates";
    $quote = fn (Customer $customer) => $this->postJson('/api/v1/pricing/quote', ['customer_id' => $customer->id, 'distance_km' => 34]);

    $quote($cdi)->assertOk()->assertJsonPath('data.cents', 400_000);
    $this->postJson("{$cdiPath}/initialize-cdi-card")->assertOk()->assertJsonPath('data.added', 2);
    $this->postJson("{$cdiPath}/initialize-cdi-card")->assertUnprocessable();
    $this->postJson("/api/v1/pricing/customers/{$safeexpress->id}/rates/initialize-cdi-card")->assertNotFound();
    $cdiRate = $cdi->rates()->get()->first(fn ($rate) => $rate->zone_rate['company_band']['id'] === $zone->id);
    $this->getJson($cdiPath)->assertOk()->assertJsonPath('data.uses_company_zones', false)
        ->assertJsonCount(2, 'data.rates');
    expect($cdiRate->source_bracket_id)->toBeNull();
    $quote($cdi)->assertOk()->assertJsonPath('data.cents', 400_000)->assertJsonPath('data.customer_rate_id', $cdiRate->id);

    $this->putJson("{$cdiPath}/{$cdiRate->id}", [
        'label' => $cdiRate->label, 'amount_cents' => 440_000,
        'band_pricing' => ['per_km_cents' => 100, 'per_kg_cents' => 0, 'minimum_cents' => 0, 'diesel_step_cents' => 0, 'diesel_baseline_cents' => 6000],
    ])->assertOk()->assertJsonPath('data.band_pricing.per_km_cents', 100);
    $quote($cdi)->assertOk()->assertJsonPath('data.cents', 443_400);
    $quote($safeexpress)->assertOk()->assertJsonPath('data.cents', 1_193_653)->assertJsonPath('data.customer_rate_id', $safeRate->id);
    $this->postJson('/api/v1/pricing/quote', ['distance_km' => 34])->assertOk()->assertJsonPath('data.cents', 400_000);
    expect($bracket->fresh()->base_cents)->toBe(400_000);
});

it('downloads the CDI trucking sheet for staff with pricing access', function (): void {
    $cdi = Customer::create(['name' => 'Convenience Distribution Inc. (CDI) - CDO', 'contact' => 'Dispatch']);
    $safe = Customer::create(['name' => 'Safeexpress', 'contact' => 'Dispatch']);
    $path = "/api/v1/pricing/customers/{$cdi->id}/rates";
    $download = "$path/rate-card.pdf";

    $this->actingAs(User::factory()->create(['role' => Role::Customer, 'customer_id' => $cdi->id]));
    $this->get($download)->assertForbidden();

    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    $this->get($download)->assertNotFound();
    $this->get("/api/v1/pricing/customers/{$safe->id}/rates/rate-card.pdf")->assertNotFound();
    zoneCard();
    expect($this->get($download)->assertOk()->assertDownload('cargorush-cdi-trucking-rate-card.pdf')->getContent())->toStartWith('%PDF');

    $this->postJson("$path/initialize-cdi-card")->assertOk();
    $file = $this->get($download)->assertOk()->assertHeader('Content-Type', 'application/pdf')
        ->assertDownload('cargorush-cdi-trucking-rate-card.pdf');
    expect($file->getContent())->toStartWith('%PDF');
});

it('checks rate permissions and keeps customer lookup within the company', function (): void {
    $customer = Customer::create(['name' => 'North Retail', 'contact' => 'North dispatch']);
    $other = $this->makeCompany('Other rate operator');
    $foreign = $this->asCompany($other, fn () => Customer::create(['name' => 'Other Retail', 'contact' => 'Other dispatch']));
    $path = "/api/v1/pricing/customers/{$customer->id}/rates";
    $foreignPath = "/api/v1/pricing/customers/{$foreign->id}/rates";
    $payload = ['label' => 'Contract rate', 'amount_cents' => 250_000];

    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    $this->getJson('/api/v1/pricing/customers?per_page=100')->assertOk()
        ->assertJsonFragment(['id' => $customer->id])->assertJsonMissing(['id' => $foreign->id]);
    $this->getJson($foreignPath)->assertNotFound();
    $this->postJson($foreignPath, $payload)->assertNotFound();
    $id = $this->postJson($path, $payload)->assertCreated()->json('data.id');

    $this->actingAs(User::factory()->create(['role' => Role::Dispatcher]));
    $this->getJson($path)->assertOk()->assertJsonPath('data.rates.0.id', $id);
    $this->putJson("{$path}/{$id}", $payload)->assertForbidden();
    $this->deleteJson("{$path}/{$id}")->assertForbidden();

    $this->actingAs(User::factory()->create(['role' => Role::Customer, 'customer_id' => $customer->id]));
    $this->getJson($path)->assertForbidden();
});

it('books a selected customer rate and preserves the snapshot when the rate card changes', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    zoneCard();
    $customer = Customer::create(['name' => 'FastExpress', 'contact' => 'Dispatch']);
    $other = Customer::create(['name' => 'CDI', 'contact' => 'Dispatch']);
    $path = "/api/v1/pricing/customers/{$customer->id}/rates";
    $rate = $this->postJson($path, ['label' => 'CDO to Butuan', 'amount_cents' => 480_125])->assertCreated()->json('data.id');
    $defaultCents = $this->postJson('/api/v1/pricing/quote', ['distance_km' => 34, 'weight_kg' => 600])
        ->assertOk()->json('data.cents');
    $booking = [
        'origin' => 'CDO', 'destination' => 'Butuan', 'cargo' => 'Dry goods', 'distance_total_m' => 34_000,
        'weight_kg' => 500, 'scheduled_at' => now()->addHours(3)->toIso8601String(), 'customer_rate_id' => $rate,
    ];

    $dispatcher = User::factory()->create(['role' => Role::Dispatcher]);
    $admin = auth()->user();
    $this->actingAs($dispatcher);
    $this->postJson('/api/v1/trips', [...$booking, 'customer_id' => $other->id])
        ->assertUnprocessable()->assertJsonValidationErrors('customer_rate_id');
    $trip = $this->postJson('/api/v1/trips', [...$booking, 'customer_id' => $customer->id])
        ->assertCreated()
        ->assertJsonPath('data.price_cents', 480_125)
        ->assertJsonPath('data.pricing_source', 'customer_rate')
        ->assertJsonPath('data.customer_rate_id', $rate)
        ->assertJsonPath('data.customer_rate_label', 'CDO to Butuan')
        ->assertJsonPath('data.pricing_zone_id', null)
        ->json('data.id');

    $this->actingAs($admin);
    $this->putJson("{$path}/{$rate}", ['label' => 'New rate', 'amount_cents' => 620_000])->assertOk();
    $this->deleteJson("{$path}/{$rate}")->assertNoContent();

    $this->actingAs($dispatcher);
    $this->patchJson("/api/v1/trips/{$trip}", ['weight_kg' => 600])
        ->assertOk()
        ->assertJsonPath('data.price_cents', 480_125)
        ->assertJsonPath('data.customer_rate_label', 'CDO to Butuan');
    $this->patchJson("/api/v1/trips/{$trip}", ['customer_id' => $other->id])
        ->assertOk()
        ->assertJsonPath('data.customer_rate_id', null)
        ->assertJsonPath('data.price_cents', $defaultCents)
        ->assertJsonPath('data.pricing_source', 'zone');
});

it('copies CDI bands as editable drafts while preserving every customer’s active pricing', function (): void {
    $admin = User::factory()->create(['role' => Role::Administrator]);
    $this->actingAs($admin);
    $zone = zoneCard(perKmCents: 0, perKgCents: 0);
    $bracket = $zone->brackets()->sole();
    $bracket->update(['driver_salary_cents' => 80_000, 'helper_salary_cents' => 45_000, 'allowance_cents' => 0]);
    $cdi = Customer::create(['name' => 'CDI', 'contact' => 'Dispatch']);
    $fastExpress = Customer::create(['name' => 'FastExpress', 'contact' => 'Dispatch']);
    $eisenlink = Customer::create(['name' => 'Eisenlink', 'contact' => 'Dispatch']);
    $this->artisan('cargo:seed-cdi-rates', ['--company' => $this->company->code])->assertSuccessful();
    $original = $cdi->rates()->sole();
    $original->update(['amount_cents' => 225_000]);
    $fastRate = $fastExpress->rates()->create(['label' => 'Butuan · 4-wheeler', 'amount_cents' => 495_000]);
    $copy = "/api/v1/pricing/customers/{$cdi->id}/rates/copy-bands";
    $fastPath = "/api/v1/pricing/customers/{$fastExpress->id}/rates";
    $quote = fn (array $data = []) => $this->postJson('/api/v1/pricing/quote', ['customer_id' => $fastExpress->id, 'distance_km' => 34, ...$data]);
    $booking = [
        'customer_id' => $fastExpress->id, 'origin' => 'Warehouse', 'destination' => 'Butuan',
        'cargo' => 'Dry goods', 'distance_total_m' => 34_000, 'weight_kg' => 500,
        'scheduled_at' => now()->addHours(3)->toIso8601String(),
    ];
    $trip = $this->postJson('/api/v1/trips', [...$booking, 'customer_rate_id' => $fastRate->id])
        ->assertCreated()->json('data.id');

    $this->postJson($copy)->assertOk()->assertJsonPath('data.customers', 2)->assertJsonPath('data.added', 2);
    $draftId = $this->getJson($fastPath)->assertOk()
        ->assertJsonCount(1, 'data.rates')->assertJsonCount(1, 'data.draft_rates')
        ->assertJsonPath('data.draft_rates.0.amount_cents', 225_000)
        ->assertJsonPath('data.draft_rates.0.crew_rates.helper_salary_cents', 45_000)
        ->assertJsonPath('data.draft_rates.0.crew_rates.allowance_cents', 0)->json('data.draft_rates.0.id');
    $this->getJson("/api/v1/pricing/customers/{$eisenlink->id}/rates")->assertOk()
        ->assertJsonPath('data.uses_eisenlink_default', true)->assertJsonCount(1, 'data.draft_rates');
    $quote(['customer_id' => $eisenlink->id])->assertOk()
        ->assertJsonPath('data.customer_rate_id', null)->assertJsonPath('data.source', 'zone');
    $quote()->assertOk()->assertJsonPath('data.customer_rate_id', $fastRate->id);
    $quote(['customer_rate_id' => $draftId])->assertUnprocessable()->assertJsonValidationErrors('customer_rate_id');
    $this->postJson('/api/v1/trips', [...$booking, 'customer_rate_id' => $draftId])
        ->assertUnprocessable()->assertJsonValidationErrors('customer_rate_id');

    $this->actingAs(User::factory()->create(['role' => Role::Dispatcher]));
    $this->getJson($fastPath)->assertOk()->assertJsonMissingPath('data.draft_rates');
    $this->postJson($copy)->assertForbidden();
    $this->actingAs($admin);
    $this->putJson("{$fastPath}/{$draftId}", [
        'label' => 'FastExpress reviewed band', 'amount_cents' => 240_000,
        'crew_rates' => ['helper_salary_cents' => 50_000],
    ])->assertOk()->assertJsonPath('data.crew_rates.helper_salary_cents', 50_000);
    $this->postJson($copy)->assertOk()->assertJsonPath('data.added', 0);
    $this->getJson($fastPath)->assertOk()->assertJsonPath('data.draft_rates.0.amount_cents', 240_000);
    $this->postJson("{$fastPath}/{$draftId}/publish")->assertNoContent();
    $this->getJson($fastPath)->assertOk()->assertJsonCount(2, 'data.rates')->assertJsonCount(0, 'data.draft_rates');
    $quote()->assertOk()->assertJsonPath('data.customer_rate_id', $fastRate->id);
    $quote(['customer_rate_id' => $draftId])->assertOk()->assertJsonPath('data.cents', 240_000)
        ->assertJsonPath('data.crew_defaults.driver_salary_cents', 80_000)
        ->assertJsonPath('data.crew_defaults.helper_salary_cents', 50_000);
    $this->getJson("/api/v1/trips/{$trip}")->assertOk()->assertJsonPath('data.price_cents', 495_000);
    expect($cdi->rates()->count())->toBe(1)
        ->and($original->refresh()->amount_cents)->toBe(225_000)
        ->and($bracket->refresh()->helper_salary_cents)->toBe(45_000);
});

it('returns to company pricing while preserving previously booked customer rates', function (): void {
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    $zone = zoneCard(baseCents: 400_000, perKmCents: 0, perKgCents: 0);
    $zone->brackets()->update(['driver_salary_cents' => 100_000, 'helper_salary_cents' => 85_000, 'allowance_cents' => 60_000]);
    $cdi = Customer::create(['name' => 'CDI', 'contact' => 'Dispatch']);
    $this->artisan('cargo:seed-cdi-rates', ['--company' => $this->company->code])->assertSuccessful();
    $customer = Customer::create(['name' => 'FastExpress', 'contact' => 'Dispatch']);
    $rate = $customer->rates()->create(['label' => 'Butuan fixed rate', 'amount_cents' => 495_000]);
    $booking = [
        'customer_id' => $customer->id, 'origin' => 'Cagayan warehouse', 'destination' => 'Butuan',
        'cargo' => 'Dry goods', 'distance_total_m' => 34_000, 'weight_kg' => 500,
        'scheduled_at' => now()->addHours(3)->toIso8601String(),
    ];
    $booked = $this->postJson('/api/v1/trips', [...$booking, 'customer_rate_id' => $rate->id])
        ->assertCreated()->assertJsonPath('data.price_cents', 495_000)->json('data.id');

    config(['cargo.customer_pricing_enabled' => false]);
    $this->getJson('/api/v1/me')->assertOk()->assertJsonPath('data.customer_pricing_enabled', false);
    $this->postJson('/api/v1/pricing/quote', ['customer_id' => $customer->id, 'distance_km' => 34])
        ->assertOk()->assertJsonPath('data.cents', 400_000)
        ->assertJsonPath('data.crew_defaults.driver_salary_cents', 100_000)
        ->assertJsonPath('data.crew_defaults.helper_salary_cents', 85_000);
    $this->postJson('/api/v1/pricing/quote', ['customer_id' => $customer->id, 'customer_rate_id' => $rate->id, 'distance_km' => 34])
        ->assertUnprocessable()->assertJsonValidationErrors('customer_rate_id');
    $this->postJson('/api/v1/trips', [...$booking, 'customer_rate_id' => $rate->id])
        ->assertUnprocessable()->assertJsonValidationErrors('customer_rate_id');
    $this->postJson('/api/v1/trips', [...$booking, 'pricing_zone_id' => $zone->id])
        ->assertCreated()->assertJsonPath('data.price_cents', 400_000)
        ->assertJsonPath('data.allowance_cents', 60_000)
        ->assertJsonPath('data.customer_rate_id', null);

    $this->patchJson("/api/v1/trips/{$booked}", ['cargo' => 'Boxes'])
        ->assertOk()->assertJsonPath('data.price_cents', 495_000)->assertJsonPath('data.customer_rate_id', $rate->id);
    $this->patchJson("/api/v1/trips/{$booked}", ['pricing_zone_id' => $zone->id, 'customer_rate_id' => null])
        ->assertOk()->assertJsonPath('data.price_cents', 400_000)->assertJsonPath('data.customer_rate_id', null);
    expect($customer->rates()->sole()->amount_cents)->toBe(495_000);
});

it('installs only the quoted Contis rows and keeps its edited card separate', function (): void {
    $options = ['--company' => $this->company->id, '--customer-only' => true];
    $this->artisan('cargo:load-contis-card', $options)->assertSuccessful();
    $customer = Customer::where('name', 'Contis')->sole();
    $rates = $customer->rates()->get();
    expect($rates)->toHaveCount(36)
        ->and($rates->where('zone_rate.band.code', 'F'))->toHaveCount(2)
        ->and($rates->where('zone_rate.band.code', 'E2'))->toHaveCount(3)
        ->and(PricingZone::count())->toBe(0);
    $rate = $rates->first(fn ($rate) => str_contains($rate->label, '10 CBM') && $rate->zone_rate['band']['code'] === 'A');
    expect($rate->amount_cents)->toBe(409200);
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    $path = "/api/v1/pricing/customers/{$customer->id}/rates";
    $this->getJson($path)->assertOk()->assertJsonCount(36, 'data.rates');
    $this->get("$path/rate-card.pdf")->assertOk()->assertDownload('cargorush-contis-trucking-rate-card.pdf');
    $rate->update(['amount_cents' => 123456]);
    $this->artisan('cargo:load-contis-card', $options)->assertSuccessful();
    expect($rate->fresh()->amount_cents)->toBe(123456)->and($customer->rates()->count())->toBe(36);
});
