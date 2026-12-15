<?php

declare(strict_types=1);

use App\Domain\Billing\Services\PricingService;
use App\Domain\Identity\Models\User;
use App\Domain\Pricing\Models\DieselPrice;
use App\Domain\Pricing\Models\PricingBracket;
use App\Domain\Pricing\Models\PricingZone;
use App\Domain\Pricing\Models\TruckCategory;
use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Shared\Enums\Role;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Vehicle\Models\Vehicle;
use Database\Seeders\NavigationSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

it('loads the Conti card into one company and can reload it without duplicating rates', function (): void {
    $company = Company::create(['name' => 'Conti Test Carrier', 'code' => 'CONTI-TEST']);
    $other = Company::create(['name' => 'Other Carrier', 'code' => 'OTHER-TEST']);
    $tenant = app(Tenant::class);
    $otherZone = $tenant->use($other, fn () => zoneCard());
    $existing = $tenant->use($company, fn () => zoneCard());
    $oldLine = $tenant->use($company, fn () => $existing->brackets()->sole()->id);

    $this->artisan('cargo:load-contis-card', ['--company' => $company->id])->assertSuccessful();

    $zone = $tenant->use($company, fn () => PricingZone::query()->where('code', 'CHILLED-A')->firstOrFail());
    $bracketIds = $tenant->use($company, fn () => $zone->brackets()->pluck('id')->all());
    $tenant->use($company, function () use ($zone): void {
        $legacy = TruckCategory::create(['key' => 'chilled', 'name' => 'Chilled']);
        $zone->update(['truck_category_id' => $legacy->id]);
        foreach ($zone->brackets as $line) {
            $line->update(['label' => str_replace('reefer', 'chilled', $line->label)]);
        }
        $zone->delete();
    });

    $this->artisan('cargo:load-contis-card', ['--company' => $company->name])->assertSuccessful();

    $tenant->use($company, function () use ($zone, $bracketIds, $existing, $oldLine): void {
        expect(PricingZone::query()->count())->toBe(16)
            ->and(PricingBracket::query()->count())->toBe(46)
            ->and(PricingZone::findOrFail($zone->id)->brackets()->pluck('id')->all())->toBe($bracketIds)
            ->and(PricingZone::findOrFail($zone->id)->truckCategory->key)->toBe('freezer')
            ->and(PricingZone::findOrFail($existing->id)->truckCategory->key)->toBe('dry-goods')
            ->and(PricingBracket::findOrFail($oldLine)->base_cents)->toBe(150_000);
    });

    $tenant->use($other, function () use ($otherZone): void {
        expect(PricingZone::query()->pluck('id')->all())->toBe([$otherZone->id])
            ->and(PricingBracket::query()->sole()->base_cents)->toBe(150_000);
    });
});

it('quotes reefer by size and preserves the existing general and class rates under dry goods', function (): void {
    $company = Company::create(['name' => 'Conti Test Carrier', 'code' => 'CONTI-TEST']);
    $tenant = app(Tenant::class);
    $tenant->use($company, function (): void {
        $recon = TruckCategory::create(['key' => 'recon-truck', 'name' => 'Recon Truck']);
        $zone = zoneCard(baseCents: 600_000, perKmCents: 0, perKgCents: 0);
        $zone->update(['code' => 'A1', 'diesel_baseline_cents' => 8_900]);
        $zone->brackets()->create([
            'truck_category_id' => $recon->id, 'label' => 'Recon', 'base_cents' => 620_000,
        ]);
        TruckSize::create(['key' => '10-wheeler', 'name' => '10 Wheeler', 'cbm' => 54]);
    });

    $this->artisan('cargo:load-contis-card', ['--company' => $company->id])->assertSuccessful();

    $tenant->use($company, function (): void {
        $pricing = app(PricingService::class);
        $reefer = TruckCategory::query()->where('key', 'freezer')->sole()->id;
        $dry = TruckCategory::query()->where('key', 'dry-goods')->sole()->id;
        $recon = TruckCategory::query()->where('key', 'recon-truck')->sole()->id;
        $size = fn (int $cbm): string => TruckSize::query()->where('cbm', $cbm)->sole()->id;
        $e2 = PricingZone::query()->where('code', 'CHILLED-E2')->sole()->id;
        $dryZone = PricingZone::query()->where('code', 'A1')->sole()->id;

        expect($pricing->breakdownFor(18_000, 0, $dry, dieselCents: 8_900)->cents)->toBe(600_000)
            ->and($pricing->breakdownFor(18_000, 0, dieselCents: 8_900)->cents)->toBe(600_000)
            ->and($pricing->breakdownFor(18_000, 0, $recon, zoneId: $dryZone, pinned: true, dieselCents: 8_900)->cents)->toBe(620_000)
            ->and($pricing->breakdownFor(18_000, 0, $reefer, $size(10), $dryZone, pinned: true, dieselCents: 8_900)->cents)->toBe(409_200)
            ->and($pricing->breakdownFor(40_000, 0, $reefer, $size(10), dieselCents: 9_000)->cents)->toBe(409_800)
            ->and($pricing->breakdownFor(41_000, 0, $reefer, $size(17), dieselCents: 8_900)->cents)->toBe(536_300)
            ->and($pricing->breakdownFor(180_000, 0, $reefer, $size(22), $e2, pinned: true, dieselCents: 8_900)->cents)->toBe(2_577_400)
            ->and($pricing->breakdownFor(560_000, 0, $reefer, $size(22), dieselCents: 11_700)->cents)->toBe(5_677_600)
            ->and($pricing->breakdownFor(561_000, 0, $reefer, $size(22), dieselCents: 8_900)->cents)->toBeNull()
            ->and($pricing->breakdownFor(18_000, 0, $reefer, $size(54), dieselCents: 8_900)->cents)->toBeNull();
    });
});

it('lets a dispatcher preview and book the selected class at the matching rate', function (): void {
    $this->seed([NavigationSeeder::class, PermissionSeeder::class, RoleSeeder::class]);
    $base = zoneCard(baseCents: 600_000, perKmCents: 0, perKgCents: 0);
    $base->update(['diesel_baseline_cents' => 8900]);
    $this->artisan('cargo:load-contis-card', ['--company' => $this->company->id])->assertSuccessful();

    $dry = TruckCategory::query()->where('key', 'dry-goods')->sole();
    $reefer = TruckCategory::query()->where('key', 'freezer')->sole();
    $size = TruckSize::query()->where('cbm', 17)->sole();
    $base->brackets()->sole()->update(['truck_size_id' => $size->id, 'driver_salary_cents' => 100_000]);
    $vehicle = Vehicle::create([
        'plate' => 'RATE-017', 'registration_no' => 'RATE-017', 'model' => 'Truck', 'capacity_kg' => 8000,
        'truck_category_id' => $dry->id, 'truck_size_id' => $size->id,
    ]);
    DieselPrice::create(['effective_on' => now()->toDateString(), 'price_per_litre_cents' => 8900]);

    $dispatcher = User::factory()->create(['role' => Role::Dispatcher]);
    expect($dispatcher->hasPermission('pricing.view'))->toBeFalse();
    $this->actingAs($dispatcher)->getJson('/api/v1/pricing/truck-categories')->assertOk()
        ->assertJsonFragment(['id' => $reefer->id, 'name' => 'Freezer / Reefer']);
    $this->getJson('/api/v1/pricing/zones?status=active')->assertOk()
        ->assertJsonFragment(['truck_category_key' => 'freezer'])
        ->assertJsonMissingPath('data.0.brackets.0.driver_salary_cents');

    foreach ([[$dry, $base, 600_000], [$reefer, PricingZone::query()->where('code', 'CHILLED-A')->sole(), 446_400]] as [$category, $zone, $cents]) {
        $preview = $this->postJson('/api/v1/pricing/quote', [
            'distance_km' => 18, 'weight_kg' => 1000, 'truck_category_id' => $category->id,
            'truck_size_id' => $size->id, 'pricing_zone_id' => $zone->id,
        ]);
        $preview->assertOk()->assertJsonPath('data.cents', $cents)->assertJsonMissingPath('data.crew_defaults');
        $this->postJson('/api/v1/trips', [
            'origin' => 'Depot', 'destination' => 'Iligan', 'cargo' => 'Boxes', 'weight_kg' => 1000,
            'scheduled_at' => now()->addDay()->toIso8601String(), 'distance_total_m' => 18_000,
            'vehicle_id' => $vehicle->id, 'truck_category_id' => $category->id, 'pricing_zone_id' => $zone->id,
        ])->assertCreated()
            ->assertJsonPath('data.truck_category_id', $category->id)
            ->assertJsonPath('data.truck_size_id', $size->id)
            ->assertJsonPath('data.pricing_zone_id', $zone->id)
            ->assertJsonPath('data.price_cents', $cents);
    }
});
