<?php

declare(strict_types=1);

use App\Domain\Driver\Models\Driver;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Services\AccessService;
use App\Domain\Shared\Enums\Role;
use App\Domain\Tenancy\Services\CompanyProvisioner;
use App\Domain\Trucker\Models\Trucker;
use App\Domain\Vehicle\Models\Vehicle;
use Database\Seeders\NavigationSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(NavigationSeeder::class);

    app(CompanyProvisioner::class)->provision($this->company);

    $this->admin = User::create([
        'name' => 'Owner', 'email' => 'owner@test.test',
        'password' => 'password', 'role' => Role::Administrator->value,
    ]);

    $this->add = fn (array $payload = []) => $this->actingAs($this->admin)
        ->postJson('/api/v1/vehicles', [
            'plate' => 'NCR 4412',
            'model' => 'Isuzu Elf 4W',
            'registration_no' => 'LTO-2024-44120',
            'capacity_kg' => 4_000,
            ...$payload,
        ]);
});

it('saves an existing plate and an unscheduled service when updating the truck owner', function (): void {
    $this->actingAs($this->admin);
    $owner = Trucker::factory()->approved()->create();
    $vehicle = ($this->add)(['plate' => 'DEMO 0001', 'odometer_km' => 120_000])->assertCreated()->json('data');
    ($this->add)(['plate' => 'DEMO 0002'])->assertCreated();
    $url = "/api/v1/vehicles/{$vehicle['id']}";

    $this->patchJson($url, [
        'plate' => $vehicle['plate'], 'odometer_km' => 120_000, 'next_service_km' => 0,
        'owner_trucker_id' => $owner->id,
    ])->assertOk()
        ->assertJsonPath('data.plate', 'DEMO 0001')
        ->assertJsonPath('data.next_service_km', 0)
        ->assertJsonPath('data.owner_trucker_id', $owner->id);

    $this->patchJson($url, ['plate' => 'DEMO 0002'])->assertUnprocessable()->assertJsonValidationErrors('plate');
    $this->patchJson($url, ['next_service_km' => 119_000])->assertUnprocessable()
        ->assertJsonValidationErrors('next_service_km');
    $this->patchJson($url, ['next_service_km' => 125_000])->assertOk()
        ->assertJsonPath('data.next_service_km', 125_000);

    $this->patchJson($url, ['odometer_km' => 126_000])->assertOk();
    $this->patchJson($url, ['next_service_km' => 125_000, 'model' => 'Updated model'])->assertOk()
        ->assertJsonPath('data.model', 'Updated model');
});

describe('the driver', function (): void {
    it('is optional, because a truck arrives before anybody is put on it', function (): void {
        $vehicle = ($this->add)()->assertCreated()->json('data');

        expect($vehicle['driver_id'])->toBeNull();
    });

    it('is still accepted when somebody does hold the keys', function (): void {
        $driver = Driver::create([
            'name' => 'Marco Reyes',
            'licence_no' => 'N01-23-456789',
            'licence_expiry' => '2029-01-01',
        ]);

        $vehicle = ($this->add)(['driver_id' => $driver->id])->assertCreated()->json('data');

        expect($vehicle['driver_id'])->toBe($driver->id);
    });
});

describe('the terms', function (): void {
    it('lets the office register a truck owner and assign them before their first sign-in', function (array $contact): void {
        $details = ['name' => 'Ana Reyes', 'business_name' => 'Reyes Hauling', ...$contact];
        $role = app(AccessService::class)->createRole(['name' => 'Truckers viewer', 'permissions' => ['truckers.view']]);
        $viewer = User::factory()->create(['role' => $role->key]);

        $this->actingAs($viewer)->postJson('/api/v1/truckers/owners', $details)->assertForbidden();
        $owner = $this->actingAs($this->admin)->postJson('/api/v1/truckers/owners', $details)
            ->assertCreated()
            ->assertJsonPath('data.login_username', 'areyes')
            ->assertJsonPath('data.phone', $contact['phone'] ?? '')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.can_take_work', false)
            ->json('data.id');

        $this->getJson('/api/v1/vehicles/owners')->assertOk()
            ->assertJsonFragment(['id' => $owner, ...$details, 'phone' => $contact['phone'] ?? '']);

        $vehicle = ($this->add)(['arrangement' => 'subcontracted', 'owner_trucker_id' => $owner])
            ->assertCreated()->assertJsonPath('data.owner_trucker_id', $owner)
            ->assertJsonPath('data.owner_trucker_name', 'Ana Reyes')->json('data.id');
        $url = "/api/v1/vehicles/{$vehicle}";
        $replacement = Trucker::factory()->approved()->create(['name' => 'Jun Reyes']);

        $this->patchJson($url, ['model' => 'Hino 500', 'owner_trucker_id' => $replacement->id])->assertOk()
            ->assertJsonPath('data.model', 'Hino 500')->assertJsonPath('data.owner_trucker_name', 'Jun Reyes');
        $this->patchJson($url, ['arrangement' => 'subcontracted', 'capacity_kg' => 5_000])->assertOk()
            ->assertJsonPath('data.owner_trucker_id', $replacement->id)->assertJsonPath('data.capacity_kg', 5_000);
        $this->patchJson($url, ['owner_trucker_id' => null])->assertUnprocessable()
            ->assertJsonValidationErrors('owner_trucker_id');
    })->with([
        'with a contact number' => [['phone' => '09171234567']],
        'with a blank contact field' => [['phone' => '']],
        'without a contact field' => [[]],
    ]);

    it('lists selectable owner details for vehicle managers and scopes assignments to the company', function (): void {
        $owner = Trucker::factory()->approved()->create([
            'name' => 'Jun Reyes', 'business_name' => 'Reyes Hauling', 'phone' => '09171234567',
        ]);
        $foreign = $this->asCompany($this->makeCompany('Other owners'), fn () => Trucker::factory()->approved()->create());
        $role = app(AccessService::class)->createRole(['name' => 'Fleet manager', 'permissions' => ['vehicles.manage']]);
        $manager = User::factory()->create(['role' => $role->key]);

        $this->actingAs($manager)->getJson('/api/v1/vehicles/owners?per_page=1')->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0', [
                'id' => $owner->id,
                'name' => 'Jun Reyes',
                'business_name' => 'Reyes Hauling',
                'phone' => '09171234567',
                'trip_ticket_email' => null,
                'trip_ticket_cc_email' => null,
                'billing_email' => null,
                'billing_cc_email' => null,
            ]);
        ($this->add)(['arrangement' => 'subcontracted', 'owner_trucker_id' => $foreign->id])
            ->assertJsonValidationErrors('owner_trucker_id');
        ($this->add)(['arrangement' => 'subcontracted', 'owner_trucker_id' => $owner->id])
            ->assertCreated()->assertJsonPath('data.owner_trucker_id', $owner->id);
    });

    it('saves and clears separate owner email addresses', function (): void {
        $owner = $this->actingAs($this->admin)->postJson('/api/v1/truckers/owners', [
            'name' => 'Ana Reyes', 'trip_ticket_email' => 'ticket@example.com', 'billing_email' => 'billing@example.com',
            'trip_ticket_cc_email' => 'dispatch@example.com',
        ])->assertCreated()->assertJsonPath('data.trip_ticket_cc_email', 'dispatch@example.com')->json('data.id');
        $url = "/api/v1/truckers/{$owner}/owner";

        $this->patchJson($url, ['billing_email' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('billing_email');
        $this->patchJson($url, ['billing_cc_email' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('billing_cc_email');
        $this->patchJson($url, ['billing_cc_email' => 'accounts@example.com'])->assertOk()
            ->assertJsonPath('data.billing_cc_email', 'accounts@example.com');
        $this->getJson('/api/v1/vehicles/owners')->assertOk()
            ->assertJsonFragment(['id' => $owner, 'trip_ticket_cc_email' => 'dispatch@example.com', 'billing_cc_email' => 'accounts@example.com']);
        $this->patchJson($url, ['billing_email' => null])->assertOk()
            ->assertJsonPath('data.trip_ticket_email', 'ticket@example.com')
            ->assertJsonPath('data.billing_email', null);
        $this->patchJson($url, ['billing_cc_email' => null])->assertOk()
            ->assertJsonPath('data.billing_cc_email', null);

        $foreign = $this->asCompany($this->makeCompany('Other owners'), fn () => Trucker::factory()->approved()->create());
        $this->patchJson("/api/v1/truckers/{$foreign->id}/owner", ['billing_email' => 'billing@example.com'])->assertNotFound();
    });

    it('owes nobody anything on a truck the fleet owns', function (): void {
        ($this->add)(['arrangement' => 'owned'])->assertCreated();

        $vehicle = Vehicle::query()->firstOrFail();

        expect($vehicle->rent_cents)->toBeNull()
            ->and($vehicle->share_bp)->toBeNull()
            ->and($vehicle->owner_trucker_id)->toBeNull();
    });

    it('records an optional fleet truck owner without creating a revenue sharing arrangement', function (): void {
        $owner = Trucker::factory()->approved()->create();
        ($this->add)(['arrangement' => 'owned', 'owner_trucker_id' => $owner->id])->assertCreated()
            ->assertJsonPath('data.owner_trucker_id', $owner->id)
            ->assertJsonPath('data.owner_trucker_name', $owner->name)
            ->assertJsonPath('data.shares_revenue', false);
    });

    it('saves a flat-rented truck with a payment day and no rent amount', function (): void {
        ($this->add)(['arrangement' => 'rented', 'rent_due_day' => 0])->assertJsonValidationErrors('rent_due_day');
        ($this->add)(['arrangement' => 'rented', 'rent_due_day' => 15])->assertCreated()
            ->assertJsonPath('data.rent_cents', null)
            ->assertJsonPath('data.rent_due_day', 15);
    });

    it('takes a flat-rented truck with its monthly figure', function (): void {
        ($this->add)([
            'arrangement' => 'rented',
            'rent_cents' => 5_000_000,
            'owner_name' => 'Delfin Uy',
        ])->assertCreated();

        expect(Vehicle::query()->firstOrFail()->rent_cents)->toBe(5_000_000);
    });

    it('insists on somebody to pay when a truck shares what it earns', function (): void {
        ($this->add)(['arrangement' => 'rented_share', 'share_bp' => 1500])
            ->assertStatus(422)
            ->assertJsonValidationErrors('owner_trucker_id');
    });

    it('refuses a share that is a typo rather than a negotiation', function (): void {
        ($this->add)(['arrangement' => 'rented_share', 'share_bp' => 9000])
            ->assertStatus(422);
    });
});
