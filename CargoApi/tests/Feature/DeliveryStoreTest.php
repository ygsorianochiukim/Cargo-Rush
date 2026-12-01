<?php

declare(strict_types=1);

use App\Domain\Customer\Models\Customer;
use App\Domain\Identity\Models\User;
use App\Domain\Printing\Printables\TripTicketPrintable;
use App\Domain\Shared\Enums\Role;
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

it('books and reorders store stops for normal trips', function (): void {
    $north = $this->postJson('/api/v1/delivery-stores', ['name' => 'North', 'address' => 'North Road', 'store_number' => '0042'])
        ->assertCreated()->assertJsonPath('data.status', 'active')->assertJsonPath('data.store_number', '0042')->json('data.id');
    $south = $this->postJson('/api/v1/delivery-stores', ['address' => 'South Road', 'store_number' => '0007'])
        ->assertCreated()->assertJsonPath('data.name', null)->assertJsonPath('data.store_number', '0007')->json('data.id');

    $this->getJson('/api/v1/delivery-stores?status=active')->assertOk()->assertJsonCount(2, 'data');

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
    $this->getJson('/api/v1/delivery-stores?status=active')->assertOk()->assertJsonCount(1, 'data');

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

it('uses the trip destination for a store entered without an address', function (): void {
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
    expect($printable['pages'][0]['tables']['legs']['rows'][1]['location'])->toBe('0089 · WAREHOUSE ANNEX');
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
    $other = $this->makeCompany('Other Haulage');
    $foreign = $this->asCompany($other, fn () => DeliveryStore::create(['name' => 'Hidden', 'address' => 'Side Road']));
    $local = DeliveryStore::create(['name' => 'Local', 'address' => 'Main Road']);

    ($this->book)(['destination' => 'Manual destination'])
        ->assertCreated()->assertJsonPath('data.trip_type', 'normal')->assertJsonPath('data.delivery_stops', []);
    ($this->book)(['destination' => 'Manual destination', 'trip_type' => 'delivered'])
        ->assertUnprocessable()->assertJsonValidationErrors(['trip_type']);
    ($this->book)(['store_ids' => [$local->id, $local->id]])
        ->assertUnprocessable()->assertJsonValidationErrors(['store_ids.0']);
    ($this->book)(['store_ids' => [$foreign->id]])
        ->assertUnprocessable()->assertJsonValidationErrors(['store_ids.0']);

    $this->patchJson("/api/v1/delivery-stores/{$foreign->id}", ['status' => 'inactive'])->assertNotFound();
    $this->getJson('/api/v1/delivery-stores')->assertOk()->assertJsonCount(1, 'data');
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
    $saved = $this->patchJson($path, ['store_ids' => [$store->id]])->assertOk()
        ->assertJsonPath('data.delivery_stops.0.store_number', '0042')->json('data');

    foreach (['destination', 'destination_lat', 'destination_lng', 'distance_total_m', 'price_cents', 'status', 'billed_at', 'invoice'] as $field) {
        expect($saved[$field])->toBe($trip[$field]);
    }

    $this->getJson("/api/v1/trips/{$trip['id']}/ticket")->assertOk()
        ->assertJsonPath('data.trip.delivery_stops.0.store_id', $store->id);
    $this->patchJson($path, ['store_ids' => []])->assertOk()->assertJsonPath('data.delivery_stops', []);
});
