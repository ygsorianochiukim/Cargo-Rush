<?php

declare(strict_types=1);

use App\Domain\Driver\Models\Driver;
use App\Domain\Finance\Models\Truck;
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

it('pages only the signed-in crew member’s delivered trips by delivery date across months', function (): void {
    $driving = Trip::findOrFail(($this->waiting)());
    $helping = Trip::findOrFail(($this->waiting)(['driver_id' => $this->helper->id, 'helper_ids' => [$this->driver->id]]));
    $other = Trip::findOrFail(($this->waiting)(['driver_id' => $this->helper->id, 'helper_ids' => []]));
    ($this->waiting)();
    foreach ([$driving, $helping, $other] as $trip) {
        $trip->update(['status' => StatusValue::Delivered, 'scheduled_at' => now()->subMonths(3)]);
    }
    $driving->deliveryLog()->create(['delivered_at' => now()->subMonths(2), 'status' => StatusValue::Delivered]);
    $delivery = $helping->deliveryLog()->create(['delivered_at' => now()->subDay(), 'status' => StatusValue::Delivered]);

    $url = '/api/v1/trips/assignments?status=delivered&per_page=1&driver_id='.$this->helper->id;
    $this->actingAs($this->marco)->getJson($url)->assertOk()
        ->assertJsonPath('meta.total', 2)->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $helping->id)
        ->assertJsonPath('data.0.assignment_role', 'helper')
        ->assertJsonPath('data.0.delivered_at', $delivery->delivered_at->format('Y-m-d\TH:i:s\Z'))
        ->assertJsonMissingPath('data.0.price_cents');
    $this->getJson($url.'&page=2')->assertOk()
        ->assertJsonPath('data.0.id', $driving->id)
        ->assertJsonPath('data.0.assignment_role', 'driver');
    $this->getJson('/api/v1/trips/assignments')->assertOk()->assertJsonCount(1, 'data');
});

it('shares only completed trips between verified driver and helper logins with each trip’s original designation', function (): void {
    $this->company->update(['payroll_cutoff_days' => [5, 15, 25]]);
    $driving = Trip::findOrFail(($this->waiting)(['helper_ids' => []]));
    $other = Driver::where('name', 'Liza Tan')->firstOrFail();
    $helping = Trip::findOrFail(($this->waiting)(['driver_id' => $other->id]));
    $unrelated = Trip::findOrFail(($this->waiting)(['driver_id' => $other->id, 'helper_ids' => []]));
    $pending = ($this->waiting)(['driver_id' => $other->id]);
    $driving->update(['status' => StatusValue::Delivered, 'scheduled_at' => '2026-10-25 23:59:59']);
    $helping->update(['status' => StatusValue::Delivered, 'scheduled_at' => '2026-12-25 10:00:00']);
    $helping->deliveryLog()->create(['delivered_at' => '2026-12-26 00:00:00', 'status' => StatusValue::Delivered]);
    $unrelated->update(['status' => StatusValue::Delivered]);

    $login = User::factory()->create(['role' => 'driver', 'name' => $this->marco->name]);
    $this->helper->update(['name' => $this->driver->name, 'role' => 'helper', 'user_id' => $login->id, 'status' => 'active']);
    $args = ['company' => $this->company->id, 'driver' => $this->driver->id, 'helper' => $this->helper->id];
    $driverUrl = '/api/v1/trips/assignments?status=delivered';
    $helperUrl = '/api/v1/me/helper-trips?status=delivered';
    $cutoffs = '/api/v1/me/trip-cutoffs';
    $this->actingAs($this->admin)->getJson($cutoffs)->assertForbidden();
    $this->artisan('cargo:link-trip-history', $args)->assertSuccessful();
    $this->actingAs($this->marco)->getJson($driverUrl.'&helper_id='.$this->helper->id)
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $driving->id);
    $this->actingAs($login)->getJson($helperUrl)->assertOk()->assertJsonCount(1, 'data');
    $this->getJson($cutoffs.'?driver_id='.$this->driver->id)->assertOk()->assertJsonPath('data.previous_month', null);
    $this->artisan('cargo:link-trip-history', $args + ['--apply' => true])->assertSuccessful();
    $this->artisan('cargo:link-trip-history', $args + ['--apply' => true])->assertSuccessful();

    foreach ([[$this->marco, $driverUrl], [$login, $helperUrl]] as [$user, $url]) {
        $this->actingAs($user)->getJson($url)->assertOk()
            ->assertJsonPath('meta.total', 2)->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $helping->id)->assertJsonPath('data.0.assignment_role', 'helper')
            ->assertJsonPath('data.1.id', $driving->id)->assertJsonPath('data.1.assignment_role', 'driver')
            ->assertJsonMissingPath('data.0.helper_salary_cents');
        $this->getJson($cutoffs)->assertOk()
            ->assertJsonPath('data.month', '2027-01')->assertJsonPath('data.previous_month', '2026-10')
            ->assertJsonPath('data.next_month', null)->assertJsonCount(1, 'data.cutoffs')
            ->assertJsonPath('data.cutoffs.0.end', '2027-01-05')->assertJsonCount(1, 'data.cutoffs.0.trips')
            ->assertJsonPath('data.cutoffs.0.trips.0.id', $helping->id)
            ->assertJsonPath('data.cutoffs.0.trips.0.assignment_role', 'helper')
            ->assertJsonPath('data.cutoffs.0.trips.0.pay_cents', null)
            ->assertJsonMissingPath('data.payslips');
        $this->getJson($cutoffs.'?month=2026-10')->assertOk()
            ->assertJsonPath('data.previous_month', null)->assertJsonPath('data.next_month', '2027-01')
            ->assertJsonPath('data.cutoffs.0.end', '2026-10-25')
            ->assertJsonPath('data.cutoffs.0.trips.0.id', $driving->id)
            ->assertJsonPath('data.cutoffs.0.trips.0.assignment_role', 'driver');
        $this->getJson($cutoffs.'?month=2026-12')->assertOk()->assertJsonCount(0, 'data.cutoffs');
        $this->getJson($cutoffs.'?month=bad')->assertUnprocessable();
    }
    $this->actingAs($login)->getJson('/api/v1/me/helper-trips')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $pending);
    $this->actingAs($this->marco)->getJson('/api/v1/trips/assignments')->assertOk()->assertJsonCount(0, 'data');

    $this->helper->update(['user_id' => User::factory()->create(['role' => 'driver'])->id]);
    $this->actingAs($this->marco)->getJson($driverUrl)->assertOk()->assertJsonCount(1, 'data');
    $this->getJson($cutoffs)->assertOk()->assertJsonPath('data.month', '2026-10')->assertJsonPath('data.next_month', null);
});

it('lets drivers record the current unit without reading fleet finance lists', function (): void {
    $id = ($this->waiting)();
    $this->passPreTripCheck($id);
    $truck = Truck::firstOrCreate(['vehicle_id' => $this->vehicle->id], ['label' => 'Assigned unit', 'position' => 1]);
    $this->actingAs($this->marco)->startFleetTrip($id)->assertOk();
    $this->getJson('/api/v1/finance/trucks')->assertForbidden();
    $this->getJson('/api/v1/finance/routes')->assertForbidden();
    $this->getJson('/api/v1/trips/current')->assertOk()->assertJsonPath('data.ledger_truck_id', $truck->id);
    $this->postJson('/api/v1/ledger', [
        'truck_id' => $truck->id,
        'date' => now()->toDateString(),
        'route' => 'Batangas',
        'trip_income_cents' => 100025,
        'allowance_cents' => 20050,
    ])->assertCreated()->assertJsonPath('data.truck_id', $truck->id)
        ->assertJsonPath('data.net_income_cents', 79975);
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
