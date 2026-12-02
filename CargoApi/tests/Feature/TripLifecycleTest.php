<?php

declare(strict_types=1);

use App\Domain\Delivery\Models\DeliveryLog;
use App\Domain\Driver\Models\Driver;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Trip\Models\Trip;
use App\Domain\Vehicle\Models\Vehicle;
use Database\Seeders\Demo\FleetSeeder;
use Database\Seeders\NavigationSeeder;

beforeEach(function (): void {
    zoneCard();

    $this->seed(NavigationSeeder::class);
    $this->seed(FleetSeeder::class);

    $this->admin = User::where('email', 'admin@cargorush.ph')->firstOrFail();
    $this->driver = Driver::where('name', 'Marco Reyes')->firstOrFail();
    $this->helper = Driver::where('name', 'Jun Abad')->firstOrFail();
    $this->vehicle = Vehicle::where('plate', 'NCR 4412')->firstOrFail();

    $this->payload = [
        'origin' => 'Manila',
        'destination' => 'Batangas',
        'cargo' => 'Dry goods, 12 pallets',
        'weight_kg' => 3200,
        'driver_id' => $this->driver->id,
        'helper_ids' => [$this->helper->id],
        'vehicle_id' => $this->vehicle->id,
        'scheduled_at' => now()->addHours(3)->toIso8601String(),
    ];
});

it('assigns the reference itself and opens a delivery log with the trip', function (): void {
    $response = $this->actingAs($this->admin)
        ->postJson('/api/v1/trips', $this->payload)
        ->assertCreated();

    $id = $response->json('data.id');

    expect($response->json('data.reference'))->toMatch('/^CTS-\d{6}-\d{5}$/')
        ->and(DeliveryLog::where('trip_id', $id)->exists())->toBeTrue();
});

it('saves multiple trip categories with or without separate cargo details', function (): void {
    $payload = [...$this->payload, 'cargo' => null, 'trip_categories' => ['Dry goods', 'Packaging']];
    $url = '/api/v1/trips';
    $id = $this->actingAs($this->admin)->postJson($url, $payload)->assertCreated()
        ->assertJsonPath('data.trip_categories', ['Dry goods', 'Packaging'])
        ->assertJsonPath('data.cargo', 'Dry goods, Packaging')->json('data.id');

    $this->patchJson("{$url}/{$id}", ['cargo' => '12 pallets', 'trip_categories' => ['Dry goods', 'Returns']])
        ->assertOk()->assertJsonPath('data.cargo', '12 pallets');
    $this->getJson("{$url}/{$id}")->assertOk()
        ->assertJsonPath('data.trip_categories', ['Dry goods', 'Returns']);

    $this->patchJson("{$url}/{$id}", ['trip_categories' => []])->assertOk()
        ->assertJsonPath('data.trip_categories', [])->assertJsonPath('data.cargo', '12 pallets');
    $this->postJson($url, [...$payload, 'trip_categories' => []])->assertUnprocessable()
        ->assertJsonValidationErrors('cargo');
});

it('makes saved category options available to trips within the same company', function (): void {
    $url = '/api/v1/trip-categories';
    $this->actingAs($this->admin)->getJson($url)->assertOk()
        ->assertJsonPath('data', ['Dry goods', 'Stock transfer']);
    $this->postJson($url, ['name' => 'Retail Returns'])->assertCreated()
        ->assertJsonPath('data.name', 'Retail Returns');
    $this->postJson($url, ['name' => 'retail   returns'])->assertUnprocessable()
        ->assertJsonValidationErrors('name');
    $this->postJson($url, ['name' => 'Dry Goods'])->assertUnprocessable()
        ->assertJsonValidationErrors('name');
    $this->getJson($url)->assertOk()
        ->assertJsonPath('data', ['Dry goods', 'Stock transfer', 'Retail Returns']);

    $other = $this->makeCompany('Other Trip Operator');
    $otherAdmin = $this->asCompany($other, fn () => User::factory()->create(['role' => 'administrator']));
    $this->actingAs($otherAdmin)->getJson($url)->assertOk()
        ->assertJsonPath('data', ['Dry goods', 'Stock transfer']);
});

it('archives and restores trip category options without changing existing trips', function (): void {
    $url = '/api/v1/trip-categories';
    $this->actingAs($this->admin)->postJson($url, ['name' => 'Returns'])->assertCreated();
    $id = $this->postJson('/api/v1/trips', [...$this->payload, 'trip_categories' => ['Returns']])
        ->assertCreated()->json('data.id');

    $this->patchJson("{$url}/archive", ['name' => 'Returns', 'archived' => true])
        ->assertOk()->assertJsonPath('data.archived', true);
    $this->getJson($url)->assertOk()->assertJsonPath('data', ['Dry goods', 'Stock transfer']);
    $this->getJson("{$url}/catalog")->assertOk()->assertJsonFragment(['name' => 'Returns', 'archived' => true]);
    $this->getJson("/api/v1/trips/{$id}")->assertOk()->assertJsonPath('data.trip_categories', ['Returns']);

    $this->patchJson("{$url}/archive", ['name' => 'Dry goods', 'archived' => true])->assertOk();
    $this->getJson($url)->assertOk()->assertJsonPath('data', ['Stock transfer']);
    $this->patchJson("{$url}/archive", ['name' => 'Returns', 'archived' => false])->assertOk();
    $this->getJson($url)->assertOk()->assertJsonPath('data', ['Stock transfer', 'Returns']);
});

it('refuses a reference chosen by the client', function (): void {
    $response = $this->actingAs($this->admin)
        ->postJson('/api/v1/trips', [...$this->payload, 'reference' => 'CR-00001'])
        ->assertCreated();

    expect($response->json('data.reference'))->not->toBe('CR-00001');
});

it('will not book the same person as driver and helper', function (): void {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/trips', [...$this->payload, 'helper_ids' => [$this->driver->id]])
        ->assertStatus(422)
        ->assertJsonValidationErrors('helper_ids.0');
});

it('will not accept an ETA before departure', function (): void {
    $this->actingAs($this->admin)
        ->postJson('/api/v1/trips', [
            ...$this->payload,
            'eta' => now()->addHour()->toIso8601String(),
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('eta');
});

it('writes a dispatch record when the unit goes out', function (): void {
    $id = $this->actingAs($this->admin)->postJson('/api/v1/trips', $this->payload)->json('data.id');

    $this->actingAs($this->admin)
        ->postJson("/api/v1/trips/{$id}/dispatch", ['location' => 'Manila depot · Bay 3'])
        ->assertOk()
        ->assertJsonPath('data.status', StatusValue::InTransit->value);

    $trip = Trip::with('dispatchRecord')->findOrFail($id);

    expect($trip->dispatchRecord)->not->toBeNull()
        ->and($trip->dispatchRecord->location)->toBe('Manila depot · Bay 3');
});

it('starts a trip from the office status and keeps its original departure on later edits', function (): void {
    $created = $this->actingAs($this->admin)->postJson('/api/v1/trips', [
        ...$this->payload,
        'status' => 'in_transit',
    ])->assertCreated()->assertJsonPath('data.status', 'in_transit')->json('data');

    $departure = Trip::findOrFail($created['id'])->dispatchRecord;
    expect($departure->vehicle_id)->toBe($this->vehicle->id)
        ->and($departure->location)->toBe($this->payload['origin'])
        ->and($created['dispatched_at'])->toBe($departure->dispatched_at->toIso8601ZuluString());

    $this->travel(10)->minutes();
    $this->patchJson('/api/v1/trips/'.$created['id'], ['status' => 'in_transit', 'cargo' => 'Updated load'])
        ->assertOk()
        ->assertJsonPath('data.cargo', 'Updated load')
        ->assertJsonPath('data.dispatched_at', $created['dispatched_at']);
    $this->travelBack();
});

it('records departure when an existing scheduled trip is marked traveling', function (): void {
    $id = $this->actingAs($this->admin)->postJson('/api/v1/trips', [
        ...$this->payload,
        'status' => 'scheduled',
        'pickup_place' => 'Bay 3',
    ])->assertCreated()->assertJsonPath('data.dispatched_at', null)->json('data.id');

    $this->patchJson('/api/v1/trips/'.$id, ['status' => 'in_transit'])->assertOk()
        ->assertJsonPath('data.status', 'in_transit');
    $this->getJson('/api/v1/trips/'.$id)->assertOk()->assertJsonPath('data.dispatched_at',
        Trip::findOrFail($id)->dispatchRecord->dispatched_at->toIso8601ZuluString());
    expect(Trip::findOrFail($id)->dispatchRecord->location)->toBe('Bay 3');
});

it('closes the trip, its dispatch record and its delivery log together', function (): void {
    $id = $this->actingAs($this->admin)->postJson('/api/v1/trips', $this->payload)->json('data.id');
    $before = $this->driver->trips_completed;

    $this->actingAs($this->admin)
        ->postJson("/api/v1/trips/{$id}/dispatch", ['location' => 'Manila depot · Bay 3']);

    $this->actingAs($this->admin)
        ->postJson("/api/v1/trips/{$id}/complete", [
            'receiver_name' => 'L. Tan',
        ])
        ->assertOk()
        ->assertJsonPath('data.status', StatusValue::Delivered->value);

    $trip = Trip::with(['dispatchRecord', 'deliveryLog', 'driver'])->findOrFail($id);

    expect($trip->deliveryLog->pod_ref)->toStartWith('POD-')
        ->and($trip->deliveryLog->delivered_at)->not->toBeNull()
        ->and($trip->dispatchRecord->arrived_at)->not->toBeNull()
        ->and($trip->driver->trips_completed)->toBe($before + 1);
});

it('scopes the driver endpoints to whoever is calling', function (): void {
    $marco = User::where('email', 'marco@cargorush.ph')->firstOrFail();

    $this->actingAs($this->admin)->postJson('/api/v1/trips', [
        ...$this->payload,
        'status' => StatusValue::Assigned->value,
    ]);

    $this->actingAs($marco)->getJson('/api/v1/trips/pending')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->actingAs($this->admin)->getJson('/api/v1/trips/pending')->assertNotFound();
});

describe('where a trip starts and ends', function (): void {
    it('books a trip with no coordinates at all', function (): void {
        $this->actingAs($this->admin)->postJson('/api/v1/trips', $this->payload)
            ->assertCreated()
            ->assertJsonPath('data.origin_lat', null)
            ->assertJsonPath('data.mapped', false);
    });

    it('stores the pin for each end', function (): void {
        $this->actingAs($this->admin)->postJson('/api/v1/trips', [
            ...$this->payload,
            'origin' => 'Pagadian',
            'origin_lat' => 7.8257,
            'origin_lng' => 123.4370,
            'destination' => 'Ozamis',
            'destination_lat' => 8.1481,
            'destination_lng' => 123.8444,
        ])
            ->assertCreated()
            ->assertJsonPath('data.mapped', true)
            ->assertJsonPath('data.origin', 'Pagadian')
            ->assertJsonPath('data.destination', 'Ozamis');
    });

    it('refuses a latitude with no longitude', function (): void {
        $this->actingAs($this->admin)->postJson('/api/v1/trips', [
            ...$this->payload,
            'origin_lat' => 7.8257,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('origin_lng');
    });

    it('refuses a latitude off the earth', function (): void {
        $this->actingAs($this->admin)->postJson('/api/v1/trips', [
            ...$this->payload,
            'origin_lat' => 91,
            'origin_lng' => 123.4370,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('origin_lat');
    });

    it('works out the distance from the two pins', function (): void {
        $response = $this->actingAs($this->admin)->postJson('/api/v1/trips', [
            ...$this->payload,
            'origin_lat' => 7.8257,
            'origin_lng' => 123.4370,
            'destination_lat' => 8.1481,
            'destination_lng' => 123.8444,
        ])->assertCreated();

        expect($response->json('data.distance_total_m'))
            ->toBeGreaterThan(70_000)
            ->toBeLessThan(90_000)
            ->and($response->json('data.distance_source'))->toBe('estimate');
    });

    it('leaves a distance somebody entered alone', function (): void {
        $response = $this->actingAs($this->admin)->postJson('/api/v1/trips', [
            ...$this->payload,
            'distance_total_m' => 90_000,
            'origin_lat' => 7.8257,
            'origin_lng' => 123.4370,
            'destination_lat' => 8.1481,
            'destination_lng' => 123.8444,
        ])->assertCreated();

        expect($response->json('data.distance_total_m'))->toBe(90_000);
    });
});

describe('the driver hands the run over', function (): void {
    $onTheRoad = function (array $overrides = []) {
        $id = test()->actingAs(test()->admin)
            ->postJson('/api/v1/trips', [...test()->payload, ...$overrides])
            ->json('data.id');

        test()->actingAs(test()->admin)
            ->postJson("/api/v1/trips/{$id}/dispatch", ['location' => 'Manila depot · Bay 3']);

        return $id;
    };

    it('moves in transit to delivered against the proof', function () use ($onTheRoad): void {
        $id = $onTheRoad();
        $marco = User::where('email', 'marco@cargorush.ph')->firstOrFail();
        $before = $this->driver->trips_completed;

        $this->actingAs($marco)
            ->postJson('/api/v1/trips/current/deliver', [
                'receiver_name' => 'Ana Cruz',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', StatusValue::Delivered->value);

        $trip = Trip::with(['deliveryLog', 'driver'])->findOrFail($id);

        expect($trip->deliveryLog->pod_ref)->toStartWith('POD-')
            ->and($trip->deliveryLog->receiver_name)->toBe('Ana Cruz')
            ->and($trip->deliveryLog->delivered_at)->not->toBeNull()
            ->and($trip->deliveryLog->status)->toBe(StatusValue::Delivered)
            ->and($trip->driver->trips_completed)->toBe($before + 1);
    });

    it('will not mark a delivery complete with no proof to show for it', function () use ($onTheRoad): void {
        $onTheRoad();
        $marco = User::where('email', 'marco@cargorush.ph')->firstOrFail();

        $this->actingAs($marco)
            ->postJson('/api/v1/trips/current/deliver', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('receiver_name');
    });

    it('refuses a hand-off for a run that never left the depot', function (): void {
        $this->actingAs($this->admin)->postJson('/api/v1/trips', [
            ...$this->payload,
            'status' => StatusValue::Assigned->value,
        ]);

        $marco = User::where('email', 'marco@cargorush.ph')->firstOrFail();

        $this->actingAs($marco)
            ->postJson('/api/v1/trips/current/deliver', ['receiver_name' => 'Ana Cruz'])
            ->assertStatus(422);
    });

    it('will not credit the same run twice', function () use ($onTheRoad): void {
        $onTheRoad();
        $marco = User::where('email', 'marco@cargorush.ph')->firstOrFail();
        $before = $this->driver->trips_completed;

        $body = ['receiver_name' => 'Ana Cruz'];

        $this->actingAs($marco)->postJson('/api/v1/trips/current/deliver', $body)->assertOk();

        $this->actingAs($marco)->postJson('/api/v1/trips/current/deliver', $body)->assertStatus(422);

        expect($this->driver->fresh()->trips_completed)->toBe($before + 1);
    });

    it('closes only the caller\'s own run', function () use ($onTheRoad): void {
        $mine = $onTheRoad();
        $theirs = $onTheRoad(['driver_id' => $this->helper->id, 'helper_ids' => [$this->driver->id]]);

        $marco = User::where('email', 'marco@cargorush.ph')->firstOrFail();

        $this->actingAs($marco)
            ->postJson('/api/v1/trips/current/deliver', ['receiver_name' => 'Ana Cruz'])
            ->assertOk();

        expect(Trip::findOrFail($mine)->status)->toBe(StatusValue::Delivered)
            ->and(Trip::findOrFail($theirs)->status)->toBe(StatusValue::InTransit);
    });
});
