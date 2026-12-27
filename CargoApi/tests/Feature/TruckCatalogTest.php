<?php

declare(strict_types=1);

use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\Role;
use App\Domain\Identity\Models\User;
use App\Domain\Pricing\Models\TruckCategory;
use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Shared\Enums\Role as SystemRole;
use App\Domain\Shared\Enums\StatusValue;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\TruckCatalogSeeder;

it('backfills company catalogs without replacing customized or archived defaults', function (): void {
    $other = $this->makeCompany('Other Haulage');
    $this->seed(TruckCatalogSeeder::class);
    $category = TruckCategory::query()->where('key', 'dry-goods')->sole();
    $size = TruckSize::query()->where('key', 'standard-truck')->sole();
    $category->update(['name' => 'Box truck', 'status' => StatusValue::Inactive]);
    $size->update(['cbm' => 30]);
    $deleted = TruckCategory::query()->where('key', 'tanker')->sole();
    $deleted->delete();

    $this->seed(TruckCatalogSeeder::class);

    expect($category->refresh()->name)->toBe('Box truck')
        ->and($category->status)->toBe(StatusValue::Inactive)
        ->and($size->refresh()->cbm)->toBe(30)
        ->and($deleted->refresh()->trashed())->toBeTrue();
    $this->asCompany($other, function (): void {
        expect(TruckCategory::query()->orderBy('position')->pluck('name')->all())
            ->toBe(['Dry Goods', 'Freezer / Reefer', 'Flatbed', 'Tanker'])
            ->and(TruckSize::query()->smallestFirst()->pluck('cbm')->all())->toBe([17, 22, 28, 54]);
    });
});

it('lets fleet editors select catalog entries and preserves assignments and prices after archiving', function (): void {
    $this->seed(PermissionSeeder::class);
    $role = Role::create(['key' => 'fleet-editor', 'name' => 'Fleet editor']);
    $role->permissions()->attach(Permission::query()->where('key', 'vehicles.manage')->sole());
    $fleetEditor = User::factory()->create(['role' => $role->key]);
    $accountant = User::factory()->create(['role' => SystemRole::Accountant]);
    $catalog = '/api/v1/pricing';
    $this->actingAs($accountant);
    $category = $this->postJson($catalog.'/truck-categories', ['name' => 'Curtainside'])->assertCreated()->json('data.id');
    $size = $this->postJson($catalog.'/truck-sizes', ['name' => 'Large Trailer', 'cbm' => 60])->assertCreated()->json('data.id');
    $truckClass = ['truck_category_id' => $category, 'truck_size_id' => $size];
    zoneCard(truckCategoryId: $category);
    $quote = [...$truckClass, 'distance_km' => 20];
    $fare = $this->postJson($catalog.'/quote', $quote)->assertOk()->json('data.cents');
    expect($fare)->toBeGreaterThan(0);

    $this->actingAs($fleetEditor);
    $this->getJson($catalog.'/truck-categories?active=1')->assertOk()->assertJsonFragment(['id' => $category]);
    $this->getJson($catalog.'/truck-sizes?active=1')->assertOk()->assertJsonFragment(['id' => $size]);
    $this->postJson($catalog.'/truck-sizes', ['name' => 'Other Size', 'cbm' => 65])->assertForbidden();
    $vehicle = $this->postJson('/api/v1/vehicles', [
        ...$truckClass, 'plate' => 'CAT 1234', 'model' => 'Tractor',
        'registration_no' => 'CAT1234', 'capacity_kg' => 10_000,
    ])->assertCreated()->assertJsonPath('data.truck_category_id', $category)
        ->assertJsonPath('data.truck_size_id', $size)->json('data.id');

    $this->actingAs($accountant);
    $this->patchJson($catalog.'/truck-categories/'.$category, ['status' => 'inactive'])->assertOk();
    $this->patchJson($catalog.'/truck-sizes/'.$size, ['status' => 'inactive'])->assertOk();
    $this->getJson($catalog.'/truck-categories?active=1')->assertOk()->assertJsonMissing(['id' => $category]);
    $this->getJson($catalog.'/truck-sizes?active=1')->assertOk()->assertJsonMissing(['id' => $size]);
    $this->postJson($catalog.'/quote', $quote)->assertOk()->assertJsonPath('data.cents', $fare);

    $this->actingAs($fleetEditor)->patchJson('/api/v1/vehicles/'.$vehicle, ['model' => 'Updated tractor'])
        ->assertOk()->assertJsonPath('data.truck_category_id', $category)->assertJsonPath('data.truck_size_id', $size);
});
