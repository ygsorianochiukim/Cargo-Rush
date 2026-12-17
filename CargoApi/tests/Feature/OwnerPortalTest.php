<?php

declare(strict_types=1);

use App\Domain\Delivery\Models\DeliveryLog;
use App\Domain\Gps\Models\GpsPing;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Enums\WalletEntryKind;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trip\Models\Trip;
use App\Domain\Trucker\Models\Trucker;
use App\Domain\Trucker\Models\WalletEntry;
use App\Domain\Vehicle\Models\Vehicle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-12-15T15:30:00Z'));
    $this->login = User::factory()->create(['role' => Role::Trucker]);
    $this->owner = Trucker::factory()->approved()->create(['user_id' => $this->login->id]);
    $this->truck = Vehicle::create([
        'plate' => 'OWNER-1', 'model' => 'Hino', 'registration_no' => 'OWNER-1',
        'capacity_kg' => 8_000, 'owner_trucker_id' => $this->owner->id,
    ]);
    $this->trip = fn (array $fields = []) => Trip::create([
        'origin' => 'Iponan', 'destination' => 'Bukidnon', 'cargo' => 'Rice', 'weight_kg' => 2000,
        'vehicle_id' => $this->truck->id, 'status' => StatusValue::Scheduled, 'scheduled_at' => now()->addMinutes(15),
        ...$fields,
    ]);
});

it('shows the owner their Manila day, future trips, and completed trips by cutoff', function (): void {
    $today = ($this->trip)();
    $tomorrow = ($this->trip)(['scheduled_at' => now()->addMinutes(45)]);
    $completed = ($this->trip)(['status' => StatusValue::Delivered, 'scheduled_at' => now()->subDays(12)]);
    DeliveryLog::create(['trip_id' => $completed->id, 'delivered_at' => now()->subHour(), 'status' => StatusValue::Delivered]);
    $other = ($this->trip)(['vehicle_id' => null, 'trucker_id' => Trucker::factory()->approved()->create()->id]);

    $this->getJson('/api/v1/owners/me/trips')->assertUnauthorized();
    $this->actingAs($this->login)->getJson('/api/v1/owners/me/trips')
        ->assertOk()->assertJsonPath('data.today', '2026-12-15')->assertJsonCount(2, 'data.trips')
        ->assertJsonFragment(['id' => $today->id, 'plate' => 'OWNER-1', 'reminder_due' => true])
        ->assertJsonMissing(['id' => $other->id])->assertJsonMissing(['id' => $tomorrow->id]);
    $this->getJson('/api/v1/owners/me/trips?view=upcoming')->assertOk()->assertJsonCount(1, 'data.trips')
        ->assertJsonPath('data.trips.0.id', $tomorrow->id);
    $this->getJson('/api/v1/owners/me/trips?view=history&cutoff=2026-12-15')->assertOk()
        ->assertJsonPath('data.cutoff.start', '2026-12-06')->assertJsonPath('data.cutoff.end', '2026-12-15')
        ->assertJsonPath('data.cutoff.next', null)->assertJsonPath('data.trips.0.id', $completed->id);
    $this->getJson('/api/v1/owners/me/trips?view=history&cutoff=2026-12-05')->assertOk()->assertJsonCount(0, 'data.trips');
});

it('returns GPS reports only for active trips assigned to the signed-in owner', function (): void {
    $mine = ($this->trip)(['status' => StatusValue::InTransit]);
    $other = ($this->trip)(['status' => StatusValue::InTransit, 'vehicle_id' => null]);
    $waiting = ($this->trip)(['status' => StatusValue::InTransit]);
    $finished = ($this->trip)(['status' => StatusValue::Delivered]);

    foreach ([$mine, $other, $finished] as $trip) {
        GpsPing::create([
            'trip_id' => $trip->id, 'location' => 'Iponan', 'lat' => 8.41, 'lng' => 124.61,
            'speed_kph' => 45, 'heading' => 'NE', 'progress_pct' => 20, 'distance_done_m' => 1000, 'recorded_at' => now(),
        ]);
    }

    $response = $this->actingAs($this->login)->getJson('/api/v1/owners/me/gps')->assertOk()
        ->assertJsonCount(2, 'data.units')->assertJsonMissing(['id' => $other->id])->assertJsonMissing(['id' => $finished->id]);
    $units = collect($response->json('data.units'))->keyBy('id');
    expect($units[$mine->id]['position']['lat'])->toBe(8.41)
        ->and($units[$waiting->id]['position'])->toBeNull();
});

it('uses the booked billing cutoff when a completed trip crosses Manila midnight', function (): void {
    $this->travelTo(Carbon::parse('2026-12-15T17:00:00Z'));
    $trip = ($this->trip)(['status' => StatusValue::Delivered, 'scheduled_at' => now()->subHour()]);
    DeliveryLog::create(['trip_id' => $trip->id, 'delivered_at' => now(), 'status' => StatusValue::Delivered]);
    WalletEntry::create([
        'trucker_id' => $this->owner->id, 'trip_id' => $trip->id, 'kind' => WalletEntryKind::Earning,
        'status' => StatusValue::Paid, 'amount_cents' => 4000, 'occurred_on' => '2026-12-15',
    ]);

    $this->actingAs($this->login)->getJson('/api/v1/owners/me/trips?view=history')->assertOk()
        ->assertJsonPath('data.cutoff.start', '2026-12-16')->assertJsonCount(0, 'data.trips');
    $this->getJson('/api/v1/owners/me/trips?view=history&cutoff=2026-12-15')->assertOk()
        ->assertJsonPath('data.trips.0.id', $trip->id)->assertJsonPath('data.cutoff.next', '2026-12-16');

    $this->truck->update(['owner_trucker_id' => Trucker::factory()->approved()->create()->id]);
    $this->getJson('/api/v1/owners/me/trips?view=history&cutoff=2026-12-06&cutoff_end=2026-12-15')->assertOk()
        ->assertJsonPath('data.trips.0.id', $trip->id);

    WalletEntry::create([
        'trucker_id' => $this->owner->id, 'kind' => WalletEntryKind::Payout, 'status' => StatusValue::Paid,
        'amount_cents' => -4000, 'occurred_on' => '2026-12-16', 'period_start' => '2026-12-10', 'period_end' => '2026-12-15',
    ]);
    $this->getJson('/api/v1/owners/me/trips?view=history&cutoff=2026-12-10&cutoff_end=2026-12-15')->assertOk()
        ->assertJsonPath('data.cutoff.start', '2026-12-10')->assertJsonPath('data.trips.0.id', $trip->id);
});

it('sends one reminder per departure, skips other owners and cancellations, and removes the device on logout', function (): void {
    Http::fake(['https://exp.host/*' => Http::response(['data' => ['status' => 'ok', 'id' => 'ticket']])]);
    $token = $this->login->createToken('Owner test')->plainTextToken;
    $this->withToken($token)->putJson('/api/v1/owners/me/push-device', ['token' => 'ExpoPushToken[test-phone]'])->assertNoContent();
    $this->getJson('/api/v1/owners/me/push-device')->assertOk()->assertJsonPath('data.enabled', true);

    $mine = ($this->trip)();
    ($this->trip)(['status' => StatusValue::Cancelled]);
    ($this->trip)(['scheduled_at' => now()->addHours(2)]);
    ($this->trip)(['vehicle_id' => null, 'trucker_id' => Trucker::factory()->approved()->create()->id]);
    $this->artisan('cargo:owner-trip-reminders')->assertSuccessful();
    $this->artisan('cargo:owner-trip-reminders')->assertSuccessful();
    Http::assertSentCount(1);
    Http::assertSent(fn ($request) => $request['to'] === 'ExpoPushToken[test-phone]'
        && $request['expiration'] === $mine->scheduled_at->getTimestamp());

    $mine->update(['scheduled_at' => now()->addMinutes(55)]);
    $this->artisan('cargo:owner-trip-reminders')->assertSuccessful();
    Http::assertSentCount(2);

    $this->putJson('/api/v1/owners/me/push-device', ['token' => null])->assertNoContent();
    $this->getJson('/api/v1/owners/me/push-device')->assertOk()->assertJsonPath('data.enabled', false);
    ($this->trip)();
    $this->artisan('cargo:owner-trip-reminders')->assertSuccessful();
    Http::assertSentCount(2);

    $this->postJson('/api/v1/logout')->assertNoContent();
    $this->assertDatabaseCount('owner_push_devices', 0);
    $this->assertDatabaseCount('owner_trip_pushes', 0);
});

it('keeps owner trip data separate between companies', function (): void {
    $mine = ($this->trip)();
    $otherCompany = $this->makeCompany('Other Haulage');
    $other = app(Tenant::class)->use($otherCompany, fn () => ($this->trip)(['vehicle_id' => null, 'trucker_id' => $this->owner->id]));

    $this->actingAs($this->login)->getJson('/api/v1/owners/me/trips')->assertOk()
        ->assertJsonCount(1, 'data.trips')->assertJsonPath('data.trips.0.id', $mine->id)->assertJsonMissing(['id' => $other->id]);
});
