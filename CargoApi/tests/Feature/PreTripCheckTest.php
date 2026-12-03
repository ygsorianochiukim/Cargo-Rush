<?php

declare(strict_types=1);

use App\Domain\Customer\Models\Customer;
use App\Domain\Driver\Models\Driver;
use App\Domain\Identity\Models\User;
use App\Domain\Inspection\Models\Inspection;
use App\Domain\Notification\Models\NotificationItem;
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
    $this->marco = User::where('email', 'marco@cargorush.ph')->firstOrFail();
    $this->driver = Driver::where('name', 'Marco Reyes')->firstOrFail();
    $this->vehicle = Vehicle::where('plate', 'NCR 4412')->firstOrFail();
    $this->customer = Customer::where('name', 'Negros Fresh Mart')->firstOrFail();

    $this->waiting = fn (array $overrides = []): string => $this->actingAs($this->admin)
        ->postJson('/api/v1/trips', [
            'origin' => 'Bacolod',
            'destination' => 'Iloilo',
            'cargo' => 'Chilled produce',
            'weight_kg' => 1800,
            'customer_id' => $this->customer->id,
            'driver_id' => $this->driver->id,
            'vehicle_id' => $this->vehicle->id,
            'scheduled_at' => now()->toIso8601String(),
            'status' => StatusValue::Assigned->value,
            ...$overrides,
        ])->json('data.id');

    $this->checklist = fn (): array => $this->actingAs($this->marco)
        ->getJson('/api/v1/inspections/checklist')
        ->assertOk()
        ->json('data');

    /** @param string[] $failing */
    $this->check = function (string $tripId, array $failing = []) {
        $results = collect(($this->checklist)())
            ->mapWithKeys(fn (array $item): array => [
                $item['key'] => ! in_array($item['key'], $failing, true),
            ])
            ->all();

        return $this->actingAs($this->marco)->postJson('/api/v1/inspections', [
            'trip_id' => $tripId,
            'vehicle_id' => $this->vehicle->id,
            'driver_id' => $this->driver->id,
            'results' => $results,
        ]);
    };
});

describe('fleet inspections and departures', function (): void {
    it('starts an assigned run with an odometer photo and no inspection', function (): void {
        $id = ($this->waiting)();

        $this->actingAs($this->marco)->startFleetTrip($id)
            ->assertOk()
            ->assertJsonPath('data.status', StatusValue::InTransit->value);

        expect(Trip::findOrFail($id)->latestInspection)->toBeNull();
    });

    it('records a new inspection after a failed check', function (): void {
        $id = ($this->waiting)();
        ($this->check)($id, ['brakes'])->assertCreated()->assertJsonPath('data.good_to_go', false);
        ($this->check)($id)->assertCreated()->assertJsonPath('data.good_to_go', true);
    });

    it('marks an incomplete checklist as failed', function (): void {
        $id = ($this->waiting)();
        $this->actingAs($this->marco)->postJson('/api/v1/inspections', [
            'trip_id' => $id,
            'vehicle_id' => $this->vehicle->id,
            'driver_id' => $this->driver->id,
            'results' => ['tires' => true, 'brakes' => true, 'lights' => true, 'oil' => true],
        ])->assertCreated()->assertJsonPath('data.good_to_go', false);
    });
});

describe('what the driver is shown', function (): void {
    it('shows inspection status without requiring a check for a fleet trip', function (): void {
        ($this->waiting)();

        $queued = $this->actingAs($this->marco)->getJson('/api/v1/trips/pending')
            ->assertOk()
            ->json('data.0.inspection');

        expect($queued['required'])->toBeFalse()
            ->and($queued['passed'])->toBeFalse()
            ->and($queued['total_items'])->toBe(7)
            ->and($queued['items'])->toBe([]);
    });

    it('carries the check on the run they are on', function (): void {
        $id = ($this->waiting)();
        ($this->check)($id)->assertCreated();
        $this->actingAs($this->marco)->startFleetTrip($id)->assertOk();

        $current = $this->actingAs($this->marco)->getJson('/api/v1/trips/current')
            ->assertOk()
            ->json('data.inspection');

        expect($current['passed'])->toBeTrue()
            ->and($current['checked_by'])->toBe('Marco Reyes')
            ->and($current['inspected_at'])->not->toBeNull()
            ->and($current['passed_items'])->toBe(7)
            ->and($current['required'])->toBeFalse();
    });

    it('itemises the checklist with the labels it was answered under', function (): void {
        $id = ($this->waiting)();
        ($this->check)($id, ['coolant'])->assertCreated();

        $items = $this->actingAs($this->marco)->getJson('/api/v1/trips/pending')
            ->json('data.0.inspection.items');

        $coolant = collect($items)->firstWhere('key', 'coolant');
        $brakes = collect($items)->firstWhere('key', 'brakes');

        expect($items)->toHaveCount(7)
            ->and($coolant['label'])->toBe('Coolant and water')
            ->and($coolant['passed'])->toBeFalse()
            ->and($coolant['critical'])->toBeFalse()
            ->and($brakes['critical'])->toBeTrue();
    });

    it('tells the office when a unit is held', function (): void {
        $id = ($this->waiting)();

        ($this->check)($id, ['tires'])->assertCreated();

        expect(
            NotificationItem::query()
                ->where('title', 'Unit failed its pre-trip check')
                ->exists()
        )->toBeTrue();
    });
});

describe('what the customer is shown', function (): void {
    beforeEach(function (): void {
        $this->buyer = User::where('email', 'orders@negrosfresh.ph')->firstOrFail();
    });

    it('sees that the unit was checked before their load left', function (): void {
        $id = ($this->waiting)();
        ($this->check)($id)->assertCreated();
        $this->actingAs($this->marco)->startFleetTrip($id)->assertOk();

        $inspection = $this->actingAs($this->buyer)->getJson("/api/v1/portal/requests/{$id}")
            ->assertOk()
            ->json('data.inspection');

        expect($inspection['passed'])->toBeTrue()
            ->and($inspection['checked_by'])->toBe('Marco Reyes')
            ->and($inspection['items'])->toHaveCount(7)
            ->and($inspection['passed_items'])->toBe(7);
    });

    it('is not shown which part failed while the load is still in the yard', function (): void {
        $id = ($this->waiting)();
        ($this->check)($id, ['brakes'])->assertCreated();

        $inspection = $this->actingAs($this->buyer)->getJson("/api/v1/portal/requests/{$id}")
            ->assertOk()
            ->json('data.inspection');

        expect($inspection['passed'])->toBeFalse()
            ->and($inspection['required'])->toBeFalse()
            ->and($inspection['failures'])->toBe([])
            ->and($inspection['items'])->toBe([])
            ->and($inspection['checked_by'])->toBeNull();
    });

    it('shows it on their list of deliveries too', function (): void {
        $id = ($this->waiting)();
        ($this->check)($id)->assertCreated();

        $rows = $this->actingAs($this->buyer)->getJson('/api/v1/portal/requests')
            ->assertOk()
            ->json('data');

        $row = collect($rows)->firstWhere('id', $id);

        expect($row['inspection']['passed'])->toBeTrue();
    });

    it('cannot read another carrier check by asking for the trip', function (): void {
        $id = ($this->waiting)();
        ($this->check)($id)->assertCreated();

        expect(Inspection::query()->where('trip_id', $id)->count())->toBe(1);

        $rival = $this->makeCompany('Bay Coast Logistics');

        expect($this->asCompany($rival, fn (): int => Inspection::query()->count()))->toBe(0);
    });
});
