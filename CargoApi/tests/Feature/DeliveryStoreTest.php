<?php

declare(strict_types=1);

use App\Domain\Customer\Models\Customer;
use App\Domain\Identity\Models\User;
use App\Domain\Printing\Printables\TripTicketPrintable;
use App\Domain\Shared\Enums\Role;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Trip\Models\DeliveryStore;
use Database\Seeders\NavigationSeeder;

beforeEach(function (): void {
    zoneCard();
    $this->seed(NavigationSeeder::class);
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));

    $this->book = fn (array $fields) => $this->postJson('/api/v1/trips', [
        'origin' => 'Warehouse',
        'cargo' => 'Dry goods',
        'weight_kg' => 500,
        'distance_total_m' => 34_000,
        'scheduled_at' => now()->addHours(3)->toIso8601String(),
        ...$fields,
    ]);
});

it('imports the Cargo Rush store directory by number and preserves existing store details', function (): void {
    $cargoRush = Company::query()->where('code', 'cargorush')->first() ?? $this->makeCompany('CargoRush', 'cargorush');
    $defaultCompany = Company::query()->where('code', 'cargo-rush')->first() ?? $this->makeCompany('Cargo Rush', 'cargo-rush');
    $defaultStore = $this->asCompany($defaultCompany, function (): DeliveryStore {
        $store = DeliveryStore::query()->firstOrCreate(['store_number' => '4804']);
        $store->update(['name' => 'Default company store']);

        return $store;
    });
    $other = $this->makeCompany('Other Store Operator');
    $foreign = $this->asCompany($other, fn () => DeliveryStore::create(['store_number' => '4804', 'name' => 'Other store']));

    $this->asCompany($cargoRush, function () use ($foreign, $other): void {
        $store = DeliveryStore::query()->firstOrCreate(['store_number' => '4804']);
        $store->update(['name' => 'Existing name', 'address' => 'Existing address', 'contact' => 'Existing contact', 'status' => 'inactive']);
        DeliveryStore::query()->where('store_number', '9972')->delete();

        $migration = require database_path('migrations/2026_12_01_001200_import_stores_into_operating_cargo_rush_company.php');
        $migration->up();
        $migration->up();

        expect(DeliveryStore::query()->count())->toBe(116)
            ->and($store->refresh()->only(['name', 'address', 'contact', 'status']))->toBe([
                'name' => 'IMPASUG,ONG', 'address' => 'Existing address', 'contact' => 'Existing contact', 'status' => 'inactive',
            ]);
        $new = DeliveryStore::query()->where('store_number', '9972')->sole();
        expect($new->name)->toBe('CDO KITCHEN')->and($new->address)->toBeNull();
        expect($this->asCompany($other, fn () => $foreign->refresh()->name))->toBe('Other store');
    });
    expect($this->asCompany($defaultCompany, fn () => $defaultStore->refresh()->name))->toBe('Default company store');
});

it('books and reorders store stops for normal trips', function (): void {
    $activeStores = DeliveryStore::query()->where('status', 'active')->count();
    $north = $this->postJson('/api/v1/delivery-stores', ['name' => 'North', 'address' => 'North Road', 'store_number' => '0042'])
        ->assertCreated()->assertJsonPath('data.status', 'active')->assertJsonPath('data.store_number', '0042')->json('data.id');
    $south = $this->postJson('/api/v1/delivery-stores', ['address' => 'South Road', 'store_number' => '0007'])
        ->assertCreated()->assertJsonPath('data.name', null)->assertJsonPath('data.store_number', '0007')->json('data.id');

    $this->getJson('/api/v1/delivery-stores?status=active')->assertOk()->assertJsonPath('meta.total', $activeStores + 2);

    $trip = ($this->book)(['store_ids' => [$north, $south], 'status' => 'scheduled'])
        ->assertCreated()
        ->assertJsonPath('data.trip_type', 'normal')
        ->assertJsonPath('data.status', 'scheduled')
        ->assertJsonPath('data.destination', 'South Road')
        ->assertJsonPath('data.delivery_stops.0.store_id', $north)
        ->assertJsonPath('data.delivery_stops.0.store_number', '0042')
        ->assertJsonPath('data.delivery_stops.1.store_id', $south)
        ->assertJsonPath('data.delivery_stops.1.name', '0007')
        ->json('data.id');

    $this->patchJson("/api/v1/delivery-stores/{$north}", ['status' => 'inactive', 'address' => 'New North Road', 'store_number' => '0043'])
        ->assertOk()->assertJsonPath('data.status', 'inactive')->assertJsonPath('data.store_number', '0043');
    $this->getJson('/api/v1/delivery-stores?status=active')->assertOk()->assertJsonPath('meta.total', $activeStores + 1);

    $this->patchJson("/api/v1/trips/{$trip}", ['store_ids' => [$south, $north]])
        ->assertOk()
        ->assertJsonPath('data.trip_type', 'normal')
        ->assertJsonPath('data.destination', 'North Road')
        ->assertJsonPath('data.delivery_stops.1.store_number', '0042')
        ->assertJsonPath('data.delivery_stops.1.address', 'North Road');

    $this->getJson("/api/v1/trips/{$trip}/ticket")
        ->assertOk()
        ->assertJsonPath('data.trip.delivery_stops.0.store_id', $south)
        ->assertJsonPath('data.trip.delivery_stops.1.store_id', $north);

    $this->patchJson("/api/v1/trips/{$trip}", ['store_ids' => []])
        ->assertOk()->assertJsonPath('data.delivery_stops', [])->assertJsonPath('data.trip_type', 'normal');
    ($this->book)(['store_ids' => [$north]])->assertUnprocessable()->assertJsonValidationErrors(['store_ids.0']);
});

it('stores and clears a valid coordinate pair without requiring coordinates for older stores', function (): void {
    $store = DeliveryStore::create(['store_number' => '0003', 'name' => 'North', 'status' => 'inactive']);
    $url = "/api/v1/delivery-stores/{$store->id}";

    $this->patchJson($url, ['latitude' => 8.4856])
        ->assertUnprocessable()->assertJsonValidationErrors('longitude');
    $this->patchJson($url, ['latitude' => 91, 'longitude' => 181])
        ->assertUnprocessable()->assertJsonValidationErrors(['latitude', 'longitude']);
    $this->patchJson($url, ['latitude' => 8.4856, 'longitude' => 124.5808])
        ->assertOk()->assertJsonPath('data.latitude', 8.4856)->assertJsonPath('data.longitude', 124.5808);
    $this->getJson('/api/v1/delivery-stores?status=inactive')->assertOk()
        ->assertJsonFragment(['id' => $store->id, 'latitude' => 8.4856, 'longitude' => 124.5808]);
    $this->patchJson($url, ['latitude' => null])
        ->assertUnprocessable()->assertJsonValidationErrors('longitude');
    $this->patchJson($url, ['latitude' => null, 'longitude' => null])
        ->assertOk()->assertJsonPath('data.latitude', null)->assertJsonPath('data.longitude', null);
});

it('requires a store number and allows clearing the store name', function (): void {
    $this->postJson('/api/v1/delivery-stores', ['name' => 'North', 'address' => 'North Road'])
        ->assertUnprocessable()->assertJsonValidationErrors(['store_number']);

    $store = $this->postJson('/api/v1/delivery-stores', ['name' => 'North', 'address' => 'North Road', 'store_number' => '0042'])
        ->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/delivery-stores/{$store}", ['store_number' => ''])
        ->assertUnprocessable()->assertJsonValidationErrors(['store_number']);
    $this->postJson('/api/v1/delivery-stores', ['address' => 'North Road', 'store_number' => 'A-042'])
        ->assertUnprocessable()->assertJsonValidationErrors(['store_number']);
    $this->patchJson("/api/v1/delivery-stores/{$store}", ['store_number' => '1.5'])
        ->assertUnprocessable()->assertJsonValidationErrors(['store_number']);
    $this->patchJson("/api/v1/delivery-stores/{$store}", ['name' => ''])
        ->assertOk()->assertJsonPath('data.name', null)->assertJsonPath('data.store_number', '0042');
});

it('uses the final store name when there is no address or typed destination', function (): void {
    $first = DeliveryStore::create(['store_number' => '6554', 'name' => 'BONBON CDO']);
    $last = DeliveryStore::create(['store_number' => '4180', 'name' => 'BUGO HIGHWAY']);

    ($this->book)(['store_ids' => [$first->id, $last->id], 'destination' => null])->assertCreated()
        ->assertJsonPath('data.destination', 'BUGO HIGHWAY');
    ($this->book)(['store_ids' => [$first->id, $last->id], 'destination' => 'Manual destination'])->assertCreated()
        ->assertJsonPath('data.destination', 'Manual destination');
});

it('uses the trip destination for a store entered with only its number', function (): void {
    $store = $this->postJson('/api/v1/delivery-stores', ['store_number' => '0089'])
        ->assertCreated()->assertJsonPath('data.address', null)->json('data.id');

    ($this->book)(['store_ids' => [$store]])
        ->assertUnprocessable()->assertJsonValidationErrors(['destination']);
    $trip = ($this->book)(['store_ids' => [$store], 'destination' => 'Warehouse Annex'])
        ->assertCreated()
        ->assertJsonPath('data.destination', 'Warehouse Annex')
        ->assertJsonPath('data.delivery_stops.0.store_number', '0089')
        ->assertJsonPath('data.delivery_stops.0.address', '')
        ->json('data.id');

    $ticket = $this->getJson("/api/v1/trips/{$trip}/ticket")->assertOk()->json('data');
    $printable = app(TripTicketPrintable::class)->data($ticket);
    expect($printable['pages'][0]['tables']['legs']['rows'][1]['location'])->toBe("Store #0089\nWarehouse Annex");
});

it('keeps store stops off stock transfers and special trips', function (string $type): void {
    $store = DeliveryStore::create(['name' => 'North', 'address' => 'North Road']);
    ($this->book)(['destination' => 'Warehouse Annex', 'trip_type' => $type])
        ->assertCreated()->assertJsonPath('data.trip_type', $type)->assertJsonPath('data.delivery_stops', []);
    ($this->book)(['trip_type' => $type, 'store_ids' => [$store->id]])
        ->assertUnprocessable()->assertJsonValidationErrors(['store_ids']);

    $id = ($this->book)(['store_ids' => [$store->id]])->assertCreated()->json('data.id');
    $this->patchJson("/api/v1/trips/{$id}", ['trip_type' => $type])
        ->assertOk()->assertJsonPath('data.trip_type', $type)
        ->assertJsonPath('data.destination', 'NORTH ROAD')->assertJsonPath('data.delivery_stops', []);
    $this->patchJson("/api/v1/trips/{$id}", ['store_ids' => [$store->id]])
        ->assertUnprocessable()->assertJsonValidationErrors(['store_ids']);
    $this->patchJson("/api/v1/trips/{$id}/delivery-stores", ['store_ids' => [$store->id]])
        ->assertUnprocessable()->assertJsonValidationErrors(['store_ids']);
    $this->patchJson("/api/v1/trips/{$id}", ['trip_type' => 'normal', 'store_ids' => [$store->id]])
        ->assertOk()->assertJsonPath('data.delivery_stops.0.store_id', $store->id);
})->with(['stock_transfer', 'special']);

it('keeps manual destinations and rejects invalid trip types and inaccessible stores', function (): void {
    $existingStores = DeliveryStore::query()->count();
    $other = $this->makeCompany('Other Haulage');
    $foreign = $this->asCompany($other, fn () => DeliveryStore::create(['name' => 'Hidden', 'address' => 'Side Road']));
    $local = DeliveryStore::create(['name' => 'Local', 'address' => 'Main Road']);

    ($this->book)(['destination' => 'Manual destination'])
        ->assertCreated()->assertJsonPath('data.trip_type', 'normal')->assertJsonPath('data.delivery_stops', []);
    ($this->book)(['destination' => 'Manual destination', 'trip_type' => 'delivered'])
        ->assertUnprocessable()->assertJsonValidationErrors(['trip_type']);
    ($this->book)(['store_ids' => [$local->id, $local->id]])
        ->assertCreated()->assertJsonCount(2, 'data.delivery_stops')
        ->assertJsonPath('data.delivery_stops.0.store_id', $local->id)
        ->assertJsonPath('data.delivery_stops.1.store_id', $local->id);
    ($this->book)(['store_ids' => [$foreign->id]])
        ->assertUnprocessable()->assertJsonValidationErrors(['store_ids.0']);

    $this->patchJson("/api/v1/delivery-stores/{$foreign->id}", ['status' => 'inactive'])->assertNotFound();
    $this->getJson('/api/v1/delivery-stores')->assertOk()->assertJsonPath('meta.total', $existingStores + 1);
});

it('adds stores to a historical delivery without changing its route or invoice', function (): void {
    $trip = ($this->book)([
        'customer_id' => Customer::create(['name' => 'Partner customer', 'contact' => '09170000000'])->id,
        'destination' => 'Recorded destination',
        'destination_lat' => 8.123456,
        'destination_lng' => 124.123456,
        'store_ids' => [],
        'scheduled_at' => now()->subDays(2)->toIso8601String(),
        'status' => 'delivered',
    ])->assertCreated()->assertJsonPath('data.delivery_stops', [])->json('data');
    expect($trip['invoice'])->not->toBeNull();

    $store = DeliveryStore::create(['name' => 'Partner store', 'address' => 'Different street', 'store_number' => '0042']);
    $path = "/api/v1/trips/{$trip['id']}/delivery-stores";

    $this->patchJson($path, [])->assertUnprocessable()->assertJsonValidationErrors(['store_ids']);
    $saved = $this->patchJson($path, ['store_ids' => [$store->id, $store->id]])->assertOk()
        ->assertJsonCount(2, 'data.delivery_stops')
        ->assertJsonPath('data.delivery_stops.1.store_id', $store->id)
        ->assertJsonPath('data.delivery_stops.0.store_number', '0042')->json('data');

    foreach (['destination', 'destination_lat', 'destination_lng', 'distance_total_m', 'price_cents', 'status', 'billed_at', 'invoice'] as $field) {
        expect($saved[$field])->toBe($trip[$field]);
    }

    $this->getJson("/api/v1/trips/{$trip['id']}/ticket")->assertOk()
        ->assertJsonPath('data.trip.delivery_stops.0.store_id', $store->id);
    $this->patchJson($path, ['store_ids' => []])->assertOk()->assertJsonPath('data.delivery_stops', []);
});
