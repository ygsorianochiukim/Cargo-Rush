<?php

declare(strict_types=1);

use App\Domain\Driver\Models\Driver;
use App\Domain\Identity\Models\User;
use App\Domain\Notification\Models\NotificationItem;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Trip\Models\Trip;
use App\Domain\Trip\Services\OdometerReader;
use App\Domain\Vehicle\Models\Vehicle;
use Database\Seeders\Demo\FleetSeeder;
use Database\Seeders\NavigationSeeder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    zoneCard();

    $this->seed(NavigationSeeder::class);
    $this->seed(FleetSeeder::class);

    $this->admin = User::where('email', 'admin@cargorush.ph')->firstOrFail();
    $this->marco = User::where('email', 'marco@cargorush.ph')->firstOrFail();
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

    $this->book = function (array $overrides = []): string {
        return $this->actingAs($this->admin)
            ->postJson('/api/v1/trips', [...$this->payload, ...$overrides])
            ->json('data.id');
    };

    $this->waiting = fn (array $overrides = []): string => ($this->book)([
        'status' => StatusValue::Assigned->value,
        ...$overrides,
    ]);

    $this->alerts = fn (): int => NotificationItem::where('user_id', $this->driver->user_id)->count();
});

it('shows the driver their own dashboard assignments in either crew seat', function (): void {
    $driving = ($this->waiting)(['scheduled_at' => now()->addHour()->toIso8601String()]);
    $helping = ($this->waiting)(['driver_id' => $this->helper->id, 'helper_ids' => [$this->driver->id]]);
    ($this->waiting)(['driver_id' => $this->helper->id, 'helper_ids' => []]);

    $this->actingAs($this->marco)->getJson('/api/v1/trips/assignments?driver_id='.$this->helper->id)
        ->assertOk()->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $driving)
        ->assertJsonPath('data.0.assignment_role', 'driver')
        ->assertJsonPath('data.1.id', $helping)
        ->assertJsonPath('data.1.assignment_role', 'helper')
        ->assertJsonMissingPath('data.0.driver_salary_cents');
    $this->getJson('/api/v1/trips/pending')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $driving);
});

describe('scheduled work becomes due', function (): void {
    it('releases a scheduled trip once its time has passed, and tells the driver', function (): void {
        $id = ($this->book)([
            'status' => StatusValue::Scheduled->value,
            'scheduled_at' => now()->subMinute()->toIso8601String(),
        ]);

        expect(($this->alerts)())->toBe(0);

        $this->artisan('cargo:trips-release')->assertSuccessful();

        expect(Trip::findOrFail($id)->status)->toBe(StatusValue::Assigned)
            ->and(($this->alerts)())->toBe(1);
    });

    it('leaves work that is not due yet alone', function (): void {
        $id = ($this->book)([
            'status' => StatusValue::Scheduled->value,
            'scheduled_at' => now()->addHours(3)->toIso8601String(),
        ]);

        $this->artisan('cargo:trips-release')->assertSuccessful();

        expect(Trip::findOrFail($id)->status)->toBe(StatusValue::Scheduled)
            ->and(($this->alerts)())->toBe(0);
    });

    it('alerts once, however often the schedule runs', function (): void {
        ($this->book)([
            'status' => StatusValue::Scheduled->value,
            'scheduled_at' => now()->subMinute()->toIso8601String(),
        ]);

        $this->artisan('cargo:trips-release');
        $this->artisan('cargo:trips-release');
        $this->artisan('cargo:trips-release');

        expect(($this->alerts)())->toBe(1);
    });

    it('does not alert the whole fleet about an unassigned trip', function (): void {
        ($this->book)([
            'driver_id' => null,
            'helper_ids' => [],
            'status' => StatusValue::Scheduled->value,
            'scheduled_at' => now()->subMinute()->toIso8601String(),
        ]);

        $this->artisan('cargo:trips-release');

        expect(NotificationItem::whereNull('user_id')->count())->toBe(0);
    });
});

describe('the driver starts the run', function (): void {
    it('keeps a trip assigned when the odometer photo is missing or invalid', function (): void {
        $id = ($this->waiting)();

        $this->actingAs($this->marco)
            ->postJson("/api/v1/trips/{$id}/start")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('odometer_photo');

        $this->startFleetTrip($id, ['odometer_photo' => UploadedFile::fake()->create('odometer.txt', 1, 'text/plain')])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('odometer_photo');

        $trip = Trip::findOrFail($id);
        expect($trip->status)->toBe(StatusValue::Assigned)
            ->and($trip->dispatchRecord)->toBeNull();
        expect(Storage::disk('local')->allFiles())->toBeEmpty();
    });

    it('rolls back the dispatch when the odometer photo cannot be saved', function (): void {
        $id = ($this->waiting)();
        $this->passPreTripCheck($id);
        $this->fakeOdometerReader();
        $disk = Mockery::mock(FilesystemAdapter::class);
        $disk->shouldReceive('putFileAs')->once()->andReturn(false);
        Storage::shouldReceive('disk')->once()->with('local')->andReturn($disk);

        $this->actingAs($this->marco)->post("/api/v1/trips/{$id}/start", [
            'odometer_photo' => UploadedFile::fake()->image('odometer.jpg'),
        ], ['Accept' => 'application/json'])->assertServiceUnavailable();

        $trip = Trip::findOrFail($id);
        expect($trip->status)->toBe(StatusValue::Assigned)
            ->and($trip->dispatchRecord)->toBeNull();
    });

    it('moves assigned to in transit and opens the dispatch record', function (): void {
        $id = ($this->waiting)();
        $this->passPreTripCheck($id);

        $this->actingAs($this->marco)
            ->startFleetTrip($id, ['location' => 'Manila depot · Bay 3'])
            ->assertOk()
            ->assertJsonPath('data.status', StatusValue::InTransit->value);

        $trip = Trip::with('dispatchRecord')->findOrFail($id);

        expect($trip->dispatchRecord)->not->toBeNull()
            ->and($trip->dispatchRecord->location)->toBe('Manila depot · Bay 3')
            ->and($trip->dispatchRecord->dispatched_at)->not->toBeNull()
            ->and($trip->dispatchRecord->odometer_photo_path)->toStartWith("trip-odometers/{$id}/");
        Storage::disk('local')->assertExists($trip->dispatchRecord->odometer_photo_path);
    });

    it('falls back to the booked pickup place when the handset has no fix', function (): void {
        $id = ($this->waiting)(['pickup_place' => 'Sta. Mesa yard']);
        $this->passPreTripCheck($id);

        $this->actingAs($this->marco)->startFleetTrip($id)->assertOk();

        expect(Trip::findOrFail($id)->dispatchRecord->location)->toBe('Sta. Mesa yard');
    });

    it('will not let a driver start a run that is not theirs', function (): void {
        $id = ($this->waiting)([
            'driver_id' => $this->helper->id,
            'helper_ids' => [$this->driver->id],
        ]);

        $this->actingAs($this->marco)->startFleetTrip($id)->assertForbidden();

        expect(Trip::findOrFail($id)->status)->toBe(StatusValue::Assigned);
    });

    it('will not start scheduled work early even with an odometer photo', function (): void {
        $id = ($this->waiting)(['status' => StatusValue::Scheduled->value]);

        $this->actingAs($this->marco)->startFleetTrip($id)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'This run can start at its scheduled time.');
        expect(Trip::findOrFail($id)->status)->toBe(StatusValue::Scheduled);
    });

    it('starts a due scheduled trip with an odometer photo without waiting for the release job', function (): void {
        $id = ($this->waiting)([
            'status' => StatusValue::Scheduled->value,
            'scheduled_at' => now()->subMinute()->toIso8601String(),
        ]);

        $this->actingAs($this->marco)->getJson('/api/v1/trips/upcoming')
            ->assertOk()
            ->assertJsonPath('data.0.inspection.required', false);

        $this->startFleetTrip($id)->assertOk()->assertJsonPath('data.status', StatusValue::InTransit->value);
        $this->artisan('cargo:trips-release')->assertSuccessful();

        $trip = Trip::findOrFail($id);
        expect($trip->status)->toBe(StatusValue::InTransit);
        Storage::disk('local')->assertExists($trip->dispatchRecord->odometer_photo_path);
    });

    it('will not start a request the office has not confirmed', function (): void {
        $id = ($this->waiting)(['status' => StatusValue::Pending->value]);

        $this->actingAs($this->marco)->startFleetTrip($id)
            ->assertStatus(422);

        expect(Trip::findOrFail($id)->status)->toBe(StatusValue::Pending);
    });

    it('keeps an unconfirmed request out of the driver queue', function (): void {
        ($this->waiting)(['status' => StatusValue::Pending->value]);

        $this->actingAs($this->marco)->getJson('/api/v1/trips/pending')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    });

    it('will not put one driver on two runs at once', function (): void {
        $first = ($this->waiting)();
        $second = ($this->waiting)();
        $this->passPreTripCheck($first);
        $this->passPreTripCheck($second);

        $this->actingAs($this->marco)->startFleetTrip($first)->assertOk();
        $this->actingAs($this->marco)->startFleetTrip($second)->assertStatus(422);

        expect(Trip::findOrFail($second)->status)->toBe(StatusValue::Assigned);
    });

    it('runs the whole length of a trip from the handset', function (): void {
        $id = ($this->book)([
            'status' => StatusValue::Scheduled->value,
            'scheduled_at' => now()->subMinute()->toIso8601String(),
        ]);

        $this->artisan('cargo:trips-release');
        expect(Trip::findOrFail($id)->status)->toBe(StatusValue::Assigned);

        $this->passPreTripCheck($id);

        $this->actingAs($this->marco)->startFleetTrip($id)->assertOk();
        expect(Trip::findOrFail($id)->status)->toBe(StatusValue::InTransit);

        $this->actingAs($this->marco)
            ->deliverFleetTrip(['receiver_name' => 'L. Tan'])
            ->assertOk();

        expect(Trip::findOrFail($id)->status)->toBe(StatusValue::Delivered);
    });

    it('reads separate starting and ending photos before advancing the trip', function (): void {
        $id = ($this->waiting)();
        Storage::fake('local');
        config(['services.odometer.key' => 'fixture-token']);
        $response = fn (?int $km) => ['choices' => [['message' => ['content' => json_encode(['kilometers' => $km])]]]];
        Http::preventStrayRequests();
        Http::fake([OdometerReader::ENDPOINT => Http::sequence()
            ->push($response(null))
            ->push($response(123456))
            ->push($response(123400))
            ->push($response(123589))]);

        $driver = $this->actingAs($this->marco);
        $start = fn () => $driver->post("/api/v1/trips/{$id}/start", [
            'odometer_photo' => UploadedFile::fake()->image('starting.jpg'),
        ], ['Accept' => 'application/json']);

        $start()->assertUnprocessable()->assertJsonValidationErrors('odometer_photo');
        expect(Trip::findOrFail($id)->status)->toBe(StatusValue::Assigned);
        $start()->assertOk()->assertJsonPath('data.start_odometer_km', 123456);
        $driver->getJson('/api/v1/trips/current')->assertOk()->assertJsonPath('data.start_odometer_km', 123456);

        $body = ['trip_id' => $id, 'receiver_name' => 'L. Tan'];
        $driver->postJson('/api/v1/trips/current/deliver', $body)
            ->assertUnprocessable()->assertJsonValidationErrors('end_odometer_photo');
        $driver->deliverFleetTrip([...$body, 'end_odometer_photo' => UploadedFile::fake()->image('starting.jpg')])
            ->assertUnprocessable()->assertJsonValidationErrors('end_odometer_photo');
        $driver->deliverFleetTrip($body)->assertUnprocessable()->assertJsonValidationErrors('end_odometer_photo');
        $trip = Trip::findOrFail($id);
        expect($trip->status)->toBe(StatusValue::InTransit)->and($trip->end_odometer_km)->toBeNull();
        expect(Storage::disk('local')->allFiles('trip-odometers/'.$id))->toHaveCount(1);

        $driver->deliverFleetTrip($body)->assertOk()
            ->assertJsonPath('data.status', StatusValue::Delivered->value)
            ->assertJsonPath('data.start_odometer_km', 123456)
            ->assertJsonPath('data.end_odometer_km', 123589);
        Storage::disk('local')->assertExists($trip->refresh()->end_odometer_photo_path);
        Http::assertSentCount(4);
    });
});

describe('office booking statuses', function (): void {
    it('refuses to record a future trip as delivered', function (): void {
        $this->actingAs($this->admin)
            ->postJson('/api/v1/trips', [...$this->payload, 'status' => StatusValue::Delivered->value])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    });

    it('refuses to mark an existing future trip as delivered', function (): void {
        $id = ($this->book)();

        $this->actingAs($this->admin)
            ->patchJson("/api/v1/trips/{$id}", ['status' => StatusValue::Delivered->value])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
    });

    it('still lets the office book, assign, queue and cancel', function (): void {
        $statuses = [
            StatusValue::Scheduled,
            StatusValue::Assigned,
            StatusValue::Pending,
            StatusValue::Cancelled,
        ];

        foreach ($statuses as $status) {
            $this->actingAs($this->admin)
                ->postJson('/api/v1/trips', [...$this->payload, 'status' => $status->value])
                ->assertCreated()
                ->assertJsonPath('data.status', $status->value);
        }
    });
});
