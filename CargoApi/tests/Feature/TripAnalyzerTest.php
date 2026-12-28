<?php

declare(strict_types=1);

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Customer\Models\Customer;
use App\Domain\Delivery\Models\DeliveryLog;
use App\Domain\Identity\Models\User;
use App\Domain\Pricing\Models\DieselPrice;
use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Trip\Models\Trip;
use App\Domain\Vehicle\Models\Vehicle;
use Database\Seeders\NavigationSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

beforeEach(function (): void {
    $this->seed([NavigationSeeder::class, PermissionSeeder::class, RoleSeeder::class]);
    $this->actingAs(User::factory()->create(['role' => Role::Administrator]));
    Http::preventStrayRequests();

    $this->pastTrip = fn (array $fields = []) => Trip::create([
        'origin' => 'Depot',
        'destination' => 'Iligan',
        'cargo' => 'Boxes',
        'weight_kg' => 500,
        'scheduled_at' => now()->subDay(),
        'status' => StatusValue::Delivered,
        ...$fields,
    ]);
});

it('saves an optional pre-trip reading without setting the driver reading', function (): void {
    zoneCard();

    $id = $this->postJson('/api/v1/trips', [
        'origin' => 'Depot',
        'destination' => 'Iligan',
        'cargo' => 'Boxes',
        'weight_kg' => 500,
        'scheduled_at' => now()->addDay()->toIso8601String(),
        'distance_total_m' => 80_000,
        'pre_trip_odometer_km' => 0,
    ])->assertCreated()->assertJsonPath('data.pre_trip_odometer_km', 0)
        ->assertJsonPath('data.start_odometer_km', null)->json('data.id');

    $this->patchJson("/api/v1/trips/{$id}", ['pre_trip_odometer_km' => 1.5])
        ->assertUnprocessable()->assertJsonValidationErrors('pre_trip_odometer_km');
    $this->patchJson("/api/v1/trips/{$id}", ['pre_trip_odometer_km' => null])
        ->assertOk()->assertJsonPath('data.pre_trip_odometer_km', null);
});

it('records optional whole minutes of demurrage only for delivered Safeexpress logs', function (): void {
    $customer = Customer::create(['name' => 'Safe Express', 'contact' => 'Dispatch']);
    $trip = ($this->pastTrip)(['customer_id' => $customer->id]);
    $log = DeliveryLog::create(['trip_id' => $trip->id, 'status' => StatusValue::Delivered, 'delivered_at' => now()]);
    $url = "/api/v1/delivery-logs/{$log->id}";
    $this->patchJson("$url/demurrage", ['demurrage_minutes' => 1.5])->assertJsonValidationErrors('demurrage_minutes');
    $this->patchJson("$url/demurrage", ['demurrage_minutes' => 75])->assertOk()->assertJsonPath('data.demurrage_minutes', 75);
    $this->getJson($url)->assertOk()->assertJsonPath('data.demurrage_minutes', 75);
    $this->patchJson("$url/demurrage", ['demurrage_minutes' => null])->assertOk()->assertJsonPath('data.demurrage_minutes', null);
    $log->update(['status' => StatusValue::Assigned]);
    $this->patchJson("$url/demurrage", ['demurrage_minutes' => 15])->assertUnprocessable();
    $log->update(['status' => StatusValue::Delivered]);
    $customer->update(['name' => 'CDI']);
    $this->patchJson("$url/demurrage", ['demurrage_minutes' => 15])->assertUnprocessable();
    $this->getJson($url)->assertOk()->assertJsonMissingPath('data.demurrage_minutes');
});

it('shows ending readings in delivery logs and preserves photo readings', function (): void {
    $trip = ($this->pastTrip)(['pre_trip_odometer_km' => 100]);
    $log = DeliveryLog::create(['trip_id' => $trip->id, 'status' => StatusValue::Delivered, 'delivered_at' => now()]);
    $url = "/api/v1/delivery-logs/{$log->id}/odometer";

    $this->patchJson($url, ['end_odometer_km' => 99])->assertUnprocessable()
        ->assertJsonValidationErrors('end_odometer_km');
    $this->patchJson($url, ['end_odometer_km' => 150])->assertOk()->assertJsonPath('data.end_odometer_km', 150);
    $this->getJson('/api/v1/delivery-logs')->assertOk()->assertJsonPath('data.0.end_odometer_km', 150);
    $this->patchJson("/api/v1/trips/{$trip->id}", ['pre_trip_odometer_km' => 151])
        ->assertUnprocessable()->assertJsonValidationErrors('pre_trip_odometer_km');

    $trip->update(['end_odometer_km' => 160, 'end_odometer_photo_path' => 'odometer.jpg']);
    $this->patchJson($url, ['end_odometer_km' => 170])->assertUnprocessable();
    $this->getJson("/api/v1/delivery-logs/{$log->id}")->assertOk()
        ->assertJsonPath('data.end_odometer_km', 160)
        ->assertJsonPath('data.end_odometer_from_photo', true);
});

it('uses the company AI settings and the median of its completed trips with the same stop order', function (string $provider, string $endpoint, string $tokenField): void {
    $settings = ['llm_provider' => $provider, 'llm_model' => 'configured-model', 'llm_api_key' => 'company-test-key'];
    AssistantSetting::create($settings);
    Http::fake([$endpoint => Http::response(['choices' => [['message' => ['content' => '{"analysis":"Two completed trips inform this estimate."}']]]])]);

    $first = (string) Str::ulid();
    $second = (string) Str::ulid();
    $route = ['delivery_stops' => [['store_id' => $first], ['store_id' => $second]]];
    ($this->pastTrip)([...$route, 'start_odometer_km' => 100, 'pre_trip_odometer_km' => 50, 'end_odometer_km' => 180]);
    ($this->pastTrip)([...$route, 'pre_trip_odometer_km' => 200, 'end_odometer_km' => 300]);
    ($this->pastTrip)(['delivery_stops' => array_reverse($route['delivery_stops']), 'start_odometer_km' => 200, 'end_odometer_km' => 900]);
    $this->asCompany($this->makeCompany('Other Hauler'), fn () => ($this->pastTrip)([
        ...$route, 'start_odometer_km' => 200, 'end_odometer_km' => 950,
    ]));

    $this->postJson('/api/v1/trips/analyze', [
        'origin' => 'Depot', 'destination' => 'Iligan', 'trip_type' => 'normal',
        'store_ids' => [$first, $second], 'pre_trip_odometer_km' => 1000, 'distance_km' => 75,
    ])->assertOk()
        ->assertJsonPath('data.distance_km', 90)
        ->assertJsonPath('data.distance_source', 'route_history')
        ->assertJsonPath('data.projected_end_odometer_km', 1090)
        ->assertJsonPath('data.sample_count', 2)
        ->assertJsonPath('data.analysis', 'Two completed trips inform this estimate.');

    Http::assertSent(fn (Request $request) => $request->url() === $endpoint
        && $request->hasHeader('Authorization', 'Bearer company-test-key')
        && $request['model'] === 'configured-model' && isset($request[$tokenField]));
})->with([
    ['openai', 'https://api.openai.com/v1/chat/completions', 'max_completion_tokens'],
    ['deepseek', 'https://api.deepseek.com/chat/completions', 'max_tokens'],
]);

it('keeps the planned distance projection available without an AI key', function (): void {
    Http::fake();

    $this->postJson('/api/v1/trips/analyze', [
        'trip_type' => 'normal', 'distance_km' => 42, 'pre_trip_odometer_km' => 1000,
    ])->assertOk()
        ->assertJsonPath('data.distance_source', 'planned')
        ->assertJsonPath('data.projected_end_odometer_km', 1042)
        ->assertJsonPath('data.analysis', null);

    Http::assertNothingSent();
});

it('projects 30 litres and ₱2,670 for a 120 km trip using the 28 CBM planning assumption', function (): void {
    $size = TruckSize::create(['key' => 'test-28-cbm', 'name' => '28 CBM', 'cbm' => 28]);
    $vehicle = Vehicle::create([
        'plate' => 'FUEL-028', 'registration_no' => 'FUEL-028', 'model' => 'Truck', 'capacity_kg' => 8000, 'truck_size_id' => $size->id,
    ]);
    DieselPrice::create(['effective_on' => now()->toDateString(), 'price_per_litre_cents' => 8900]);

    $this->postJson('/api/v1/trips/analyze', [
        'trip_type' => 'normal', 'distance_km' => 120, 'vehicle_id' => $vehicle->id, 'include_ai' => false,
    ])->assertOk()
        ->assertJsonPath('data.fuel_projection.km_per_litre', 4)
        ->assertJsonPath('data.fuel_projection.efficiency_source', 'planning_assumption')
        ->assertJsonPath('data.fuel_projection.price_source', 'diesel_index')
        ->assertJsonPath('data.fuel_projection.litres', 30)
        ->assertJsonPath('data.fuel_projection.cost_cents', 267_000);
});

it('uses completed vehicle fuel history and falls back to the same truck size', function (): void {
    $size = TruckSize::create(['key' => 'test-28-cbm', 'name' => '28 CBM', 'cbm' => 28]);
    $unit = fn (string $plate) => Vehicle::create([
        'plate' => $plate, 'registration_no' => $plate, 'model' => 'Truck', 'capacity_kg' => 8000, 'truck_size_id' => $size->id,
    ]);
    $first = $unit('FUEL-01');
    $second = $unit('FUEL-02');
    $unused = $unit('FUEL-03');

    foreach ([[$first, 125], [$first, 175], [$second, 300]] as [$vehicle, $distance]) {
        $trip = ($this->pastTrip)([
            'vehicle_id' => $vehicle->id, 'truck_size_id' => $size->id,
            'pre_trip_odometer_km' => 80, 'start_odometer_km' => 100, 'end_odometer_km' => 100 + $distance,
        ]);
        DeliveryLog::create([
            'trip_id' => $trip->id, 'status' => StatusValue::Delivered, 'delivered_at' => now(), 'fuel_litres' => 50,
        ]);
    }

    $draft = ['trip_type' => 'normal', 'distance_km' => 120, 'projected_fuel_price_cents' => 8900, 'include_ai' => false];
    $this->postJson('/api/v1/trips/analyze', [...$draft, 'vehicle_id' => $first->id])->assertOk()
        ->assertJsonPath('data.fuel_projection.km_per_litre', 3)
        ->assertJsonPath('data.fuel_projection.efficiency_source', 'vehicle_history')
        ->assertJsonPath('data.fuel_projection.sample_count', 2)
        ->assertJsonPath('data.fuel_projection.cost_cents', 356_000);
    $this->postJson('/api/v1/trips/analyze', [...$draft, 'vehicle_id' => $unused->id])->assertOk()
        ->assertJsonPath('data.fuel_projection.km_per_litre', 3.5)
        ->assertJsonPath('data.fuel_projection.efficiency_source', 'truck_size_history')
        ->assertJsonPath('data.fuel_projection.sample_count', 3);

    $this->postJson('/api/v1/trips/analyze', [...$draft, 'vehicle_id' => $first->id, 'projected_km_per_litre' => 5])->assertOk()
        ->assertJsonPath('data.fuel_projection.km_per_litre', 5)
        ->assertJsonPath('data.fuel_projection.efficiency_source', 'entered')
        ->assertJsonPath('data.fuel_projection.cost_cents', 213_600);
});

it('shows a saved fuel projection on the trips list and recalculates it when distance changes', function (): void {
    zoneCard();
    $id = $this->postJson('/api/v1/trips', [
        'origin' => 'Depot', 'destination' => 'Iligan', 'cargo' => 'Boxes', 'weight_kg' => 500,
        'scheduled_at' => now()->addDay()->toIso8601String(), 'distance_total_m' => 120_000,
        'projected_km_per_litre' => 4, 'projected_fuel_price_cents' => 8900,
    ])->assertCreated()->assertJsonPath('data.fuel_projection.cost_cents', 267_000)->json('data.id');

    $this->getJson('/api/v1/trips')->assertOk()
        ->assertJsonPath('data.0.fuel_projection.litres', 30)
        ->assertJsonPath('data.0.fuel_projection.cost_cents', 267_000);
    $this->patchJson("/api/v1/trips/{$id}", ['projected_km_per_litre' => 0])
        ->assertUnprocessable()->assertJsonValidationErrors('projected_km_per_litre');
    $this->patchJson("/api/v1/trips/{$id}", ['distance_total_m' => 125_000])->assertOk()
        ->assertJsonPath('data.fuel_projection.litres', 31.25)
        ->assertJsonPath('data.fuel_projection.cost_cents', 278_125);
});
