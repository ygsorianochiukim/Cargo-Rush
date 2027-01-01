<?php

declare(strict_types=1);

use App\Domain\Driver\Models\Driver;
use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\Position;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Trip\Models\Trip;
use Database\Seeders\LiveCrewAccountsSeeder;
use Database\Seeders\NavigationSeeder;
use Database\Seeders\PositionSeeder;

beforeEach(function (): void {
    zoneCard();

    $this->seed(NavigationSeeder::class);
    $this->seed(PositionSeeder::class);

    $this->admin = User::factory()->create(['role' => Role::Administrator]);

    $this->addCrew = fn (array $payload) => $this->actingAs($this->admin)->postJson('/api/v1/drivers', $payload);

    $this->driverPayload = [
        'name' => 'Juan Dela Cruz',
        'birth_date' => '1990-05-17',
        'contact' => '0917 555 0101',
        'licence_no' => 'N02-14-882301',
        'licence_expiry' => '2029-08-31',
    ];

    $this->helperPayload = [
        'role' => 'helper',
        'name' => 'Pedro Santos',
        'birth_date' => '1995-10-02',
        'contact' => '0917 555 0202',
    ];
});

describe('the helper roster', function (): void {
    it('keeps crew names and login numbers in sync across HR, fleet and the user account', function (string $role): void {
        $this->company->forceFill(['code' => 'cargorush-trucking-services'])->save();
        $payload = $role === 'driver' ? $this->driverPayload : $this->helperPayload;
        $id = ($this->addCrew)($payload)->assertCreated()->json('data.id');
        config(['cargo.internal_driver_sign_in' => true]);
        $this->seed(LiveCrewAccountsSeeder::class);
        $employee = Employee::where('driver_id', $id)->firstOrFail();
        $user = $employee->user;
        expect($user->phone)->toBe($payload['contact']);
        $password = 'fixture-personal-password';
        $user->forceFill(['password' => $password, 'must_change_password' => false])->save();
        $hash = $user->password;
        $login = ['password' => $password, 'device_name' => 'test-phone'];
        $this->actingAs($this->admin)->patchJson('/api/v1/employees/'.$employee->id, [
            'last_name' => 'Del Rosario', 'contact' => '09175550112',
        ])->assertOk();
        expect($user->refresh()->phone)->toBe('09175550112')
            ->and($user->name)->toBe($employee->refresh()->fullName())
            ->and($employee->driver->name)->toBe($user->name)
            ->and($employee->driver->contact)->toBe('09175550112');
        $this->postJson('/api/v1/driver-login', $login + ['contact' => $payload['contact']])->assertUnprocessable();
        $this->postJson('/api/v1/driver-login', $login + ['contact' => '+63 917 555 0112'])->assertCreated()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.can_view_helper_trips', $role === 'helper');

        $this->actingAs($this->admin)->patchJson('/api/v1/drivers/'.$id, ['contact' => '09175550113'])->assertOk();
        expect($user->refresh()->phone)->toBe('09175550113')
            ->and($employee->refresh()->contact)->toBe('09175550113')
            ->and($employee->last_name)->toBe('Del Rosario');
        $this->actingAs($this->admin)->patchJson('/api/v1/drivers/'.$id, ['name' => 'New Name'])->assertOk();
        expect($user->refresh()->name)->toBe('New Name')->and($user->phone)->toBe('09175550113');

        $user->update(['phone' => '09175550114', 'name' => 'Alex Reyes']);
        expect($employee->refresh()->contact)->toBe('09175550114')
            ->and($employee->fullName())->toBe('Alex Reyes')
            ->and($employee->driver->name)->toBe('Alex Reyes')
            ->and($employee->driver->contact)->toBe('09175550114');
        $this->postJson('/api/v1/driver-login', $login + ['contact' => '09175550113'])->assertUnprocessable();
        $this->postJson('/api/v1/driver-login', $login + ['contact' => '09175550114'])->assertCreated()->assertJsonPath('data.id', $user->id);

        $this->actingAs($this->admin)->patchJson('/api/v1/drivers/'.$id, ['contact' => null])->assertOk();
        expect($employee->refresh()->contact)->toBe('')->and($user->refresh()->phone)->toBeNull()
            ->and($user->password)->toBe($hash);
        $this->postJson('/api/v1/driver-login', $login + ['contact' => '09175550114'])->assertUnprocessable();
        $this->postJson('/api/v1/driver-login', $login + ['contact' => $employee->employee_no])->assertCreated()
            ->assertJsonPath('data.can_view_helper_trips', $role === 'helper');
    })->with(['driver', 'helper']);

    it('requires a birthday to add a driver or helper', function (): void {
        foreach ([$this->driverPayload, $this->helperPayload] as $payload) {
            unset($payload['birth_date']);
            ($this->addCrew)($payload)->assertUnprocessable()->assertJsonValidationErrors('birth_date');
        }
    });

    it('adds a helper without a licence', function (): void {
        $helper = ($this->addCrew)($this->helperPayload)->assertCreated()->json('data');

        expect($helper['role'])->toBe('helper')
            ->and($helper['licence_no'])->toBeNull()
            ->and($helper['licence_expiring'])->toBeFalse();
    });

    it('still wants a licence for a driver', function (): void {
        ($this->addCrew)(['name' => 'No Licence', 'birth_date' => '1995-10-02'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['licence_no', 'licence_expiry']);
    });

    it('keeps helpers off the driver roster and lists them on their own', function (): void {
        ($this->addCrew)($this->driverPayload)->assertCreated();
        ($this->addCrew)($this->helperPayload)->assertCreated();

        $list = fn (string $query) => collect($this->actingAs($this->admin)->getJson("/api/v1/drivers{$query}")
            ->assertOk()->json('data'))->pluck('name')->all();

        expect($list(''))->toBe(['Juan Dela Cruz'])
            ->and($list('?role=helper'))->toBe(['Pedro Santos'])
            ->and($list('?role=all'))->toBe(['Juan Dela Cruz', 'Pedro Santos']);
    });

    it('will not put a helper behind the wheel, but takes one along', function (): void {
        $driver = ($this->addCrew)($this->driverPayload)->json('data.id');
        $helper = ($this->addCrew)($this->helperPayload)->json('data.id');

        $book = fn (array $crew) => $this->actingAs($this->admin)->postJson('/api/v1/trips', [
            'origin' => 'Manila',
            'destination' => 'Batangas',
            'cargo' => 'Cement',
            'weight_kg' => 3200,
            'scheduled_at' => now()->addHour()->toIso8601String(),
            ...$crew,
        ]);

        $book(['driver_id' => $helper])
            ->assertUnprocessable()
            ->assertJsonPath('errors.driver_id.0', 'Pick someone from the driver roster to take the wheel.');

        $book(['driver_id' => $driver, 'helper_ids' => [$helper]])
            ->assertCreated()
            ->assertJsonPath('data.helper_ids', [$helper]);
    });
});

it('shows helpers only their open assignments and operational details', function (): void {
    $this->company->forceFill(['code' => 'cargorush-trucking-services'])->save();
    config(['cargo.internal_driver_sign_in' => true]);
    $driver = ($this->addCrew)($this->driverPayload)->assertCreated()->json('data.id');
    $helper = ($this->addCrew)($this->helperPayload)->assertCreated()->json('data.id');
    $other = ($this->addCrew)([...$this->helperPayload, 'name' => 'Alex Reyes', 'contact' => '09175550303'])
        ->assertCreated()->json('data.id');
    $this->seed(LiveCrewAccountsSeeder::class);
    $account = Driver::findOrFail($helper)->user;
    $account->forceFill(['must_change_password' => false])->save();

    $book = function (array $helpers, int $days) use ($driver): Trip {
        $id = $this->actingAs($this->admin)->postJson('/api/v1/trips', [
            'origin' => 'Manila', 'destination' => 'Batangas', 'cargo' => 'Cement', 'weight_kg' => 3200,
            'scheduled_at' => now()->addDays($days)->toIso8601String(),
            'driver_id' => $driver, 'helper_ids' => $helpers,
        ])->assertCreated()->json('data.id');

        return Trip::findOrFail($id);
    };
    $next = $book([$other, $helper], 1);
    $current = $book([$helper], 2);
    $book([$other], 3);
    $next->update(['delivery_stops' => [[
        'store_id' => 'private', 'name' => 'Store A', 'store_number' => '42', 'address' => 'Main St',
    ]]]);
    $current->update(['status' => StatusValue::InTransit]);

    $this->actingAs($account)->getJson('/api/v1/me')->assertOk()
        ->assertJsonPath('data.can_view_helper_trips', true)
        ->assertJsonPath('data.has_fleet_trips', false);
    $this->getJson('/api/v1/me/helper-trips?driver_id='.$other)->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $current->id)
        ->assertJsonPath('data.0.assignment_role', 'helper')
        ->assertJsonPath('data.1.id', $next->id)
        ->assertJsonPath('data.1.driver_name', 'Juan Dela Cruz')
        ->assertJsonPath('data.1.helper_names', ['Alex Reyes', 'Pedro Santos'])
        ->assertJsonPath('data.1.delivery_stops.0.address', 'Main St')
        ->assertJsonMissingPath('data.1.delivery_stops.0.store_id')
        ->assertJsonMissingPath('data.1.price_cents')
        ->assertJsonMissingPath('data.1.helper_salary_cents')
        ->assertJsonMissingPath('data.1.notes');
    $this->getJson('/api/v1/trips/pending')->assertForbidden();
    $this->getJson('/api/v1/trips/assignments')->assertForbidden();

    $next->setHelpers([$other]);
    $this->getJson('/api/v1/me/helper-trips')->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $current->id);
    $next->setHelpers([$helper]);
    $next->update(['status' => StatusValue::Cancelled]);
    $current->update(['status' => StatusValue::Delivered]);
    $this->getJson('/api/v1/me/helper-trips')->assertOk()->assertJsonPath('data', []);
    $this->getJson('/api/v1/me/helper-trips?status=delivered&driver_id='.$other)->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $current->id)
        ->assertJsonPath('data.0.assignment_role', 'helper')
        ->assertJsonPath('data.0.delivered_at', null)
        ->assertJsonMissingPath('data.0.helper_salary_cents');
    $this->actingAs($this->admin)->getJson('/api/v1/me/helper-trips?status=delivered')->assertForbidden();
    $this->actingAs($this->admin)->getJson('/api/v1/me/helper-trips')->assertForbidden();
});

describe('crew on the employee list', function (): void {
    it('enrols a new driver as an employee in the Driver position', function (): void {
        $driver = ($this->addCrew)($this->driverPayload)->assertCreated()->json('data');

        $employee = Employee::query()->where('driver_id', $driver['id'])->firstOrFail();

        expect($employee->first_name)->toBe('Juan Dela')
            ->and($employee->last_name)->toBe('Cruz')
            ->and($employee->contact)->toBe('0917 555 0101')
            ->and($employee->position)->toBe('Driver')
            ->and($employee->position_id)->toBe(Position::where('key', 'driver')->value('id'))
            ->and($employee->isActive())->toBeTrue()
            ->and($driver['employee_no'])->toBe($employee->employee_no);
    });

    it('enrols a new helper in the Helper position', function (): void {
        $helper = ($this->addCrew)($this->helperPayload)->json('data');

        expect(Employee::query()->where('driver_id', $helper['id'])->value('position'))->toBe('Helper');
    });

    it('shows them on the employees endpoint', function (): void {
        ($this->addCrew)($this->helperPayload)->assertCreated();

        $names = collect($this->actingAs($this->admin)->getJson('/api/v1/employees')->assertOk()->json('data'))
            ->map(fn (array $e): string => "{$e['first_name']} {$e['last_name']}")
            ->all();

        expect($names)->toContain('Pedro Santos');
    });

    it('carries a renamed driver over to the employee record', function (): void {
        $id = ($this->addCrew)($this->driverPayload)->json('data.id');

        $this->actingAs($this->admin)
            ->patchJson("/api/v1/drivers/{$id}", ['name' => 'Juan Reyes', 'contact' => '0918 000 0000'])
            ->assertOk();

        $employee = Employee::query()->where('driver_id', $id)->firstOrFail();

        expect($employee->fullName())->toBe('Juan Reyes')
            ->and($employee->contact)->toBe('0918 000 0000')
            ->and(Employee::query()->where('driver_id', $id)->count())->toBe(1);
    });

    it('puts an employee hired as a helper on the helper roster', function (): void {
        $this->actingAs($this->admin)->postJson('/api/v1/employees', [
            'first_name' => 'Rico',
            'last_name' => 'Bautista',
            'position_id' => Position::where('key', 'helper')->value('id'),
            'hired_on' => '2026-03-01',
            'contact' => '0918 555 0303',
        ])->assertCreated();

        $helper = Driver::query()->where('name', 'Rico Bautista')->firstOrFail();

        expect($helper->isHelper())->toBeTrue()
            ->and(Employee::query()->where('driver_id', $helper->id)->exists())->toBeTrue()
            ->and(Employee::query()->count())->toBe(1);
    });
});
