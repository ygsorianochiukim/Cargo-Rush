<?php

declare(strict_types=1);

use App\Domain\Customer\Models\Customer;
use App\Domain\Identity\Models\User;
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

it('books and reorders store stops and saves the trip type separately from its status', function (): void {
    $north = $this->postJson('/api/v1/delivery-stores', ['name' => 'North', 'address' => 'North Road', 'store_number' => '0042'])
        ->assertCreated()->assertJsonPath('data.status', 'active')->assertJsonPath('data.store_number', '0042')->json('data.id');
    $south = $this->postJson('/api/v1/delivery-stores', ['name' => 'South', 'address' => 'South Road'])
        ->assertCreated()->assertJsonPath('data.store_number', null)->json('data.id');

    $this->getJson('/api/v1/delivery-stores?status=active')->assertOk()->assertJsonCount(2, 'data');

    $trip = ($this->book)(['store_ids' => [$north, $south], 'trip_type' => 'stock_transfer', 'status' => 'scheduled'])
        ->assertCreated()
        ->assertJsonPath('data.trip_type', 'stock_transfer')
        ->assertJsonPath('data.status', 'scheduled')
        ->assertJsonPath('data.destination', 'South Road')
        ->assertJsonPath('data.delivery_stops.0.store_id', $north)
        ->assertJsonPath('data.delivery_stops.0.store_number', '0042')
        ->assertJsonPath('data.delivery_stops.1.store_id', $south)
        ->json('data.id');

    $this->patchJson("/api/v1/delivery-stores/{$north}", ['status' => 'inactive', 'address' => 'New North Road', 'store_number' => 'N-042'])
        ->assertOk()->assertJsonPath('data.status', 'inactive')->assertJsonPath('data.store_number', 'N-042');
    $this->getJson('/api/v1/delivery-stores?status=active')->assertOk()->assertJsonCount(1, 'data');

    $this->patchJson("/api/v1/trips/{$trip}", ['store_ids' => [$south, $north], 'trip_type' => 'special'])
        ->assertOk()
        ->assertJsonPath('data.trip_type', 'special')
        ->assertJsonPath('data.destination', 'North Road')
        ->assertJsonPath('data.delivery_stops.1.store_number', '0042')
        ->assertJsonPath('data.delivery_stops.1.address', 'North Road');

    $this->getJson("/api/v1/trips/{$trip}/ticket")
        ->assertOk()
        ->assertJsonPath('data.trip.delivery_stops.0.store_id', $south)
        ->assertJsonPath('data.trip.delivery_stops.1.store_id', $north);

    $this->patchJson("/api/v1/trips/{$trip}", ['store_ids' => []])
        ->assertOk()->assertJsonPath('data.delivery_stops', [])->assertJsonPath('data.trip_type', 'special');
    ($this->book)(['store_ids' => [$north]])->assertUnprocessable()->assertJsonValidationErrors(['store_ids.0']);
});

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
