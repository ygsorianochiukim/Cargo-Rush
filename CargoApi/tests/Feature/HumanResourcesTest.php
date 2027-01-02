<?php

declare(strict_types=1);

use App\Domain\Driver\Models\Driver;
use App\Domain\Hr\Models\Applicant;
use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\Position;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\Role;
use App\Domain\Tenancy\Models\Company;
use Database\Seeders\CrewAccountsSeeder;
use Database\Seeders\LiveCrewAccountsSeeder;
use Database\Seeders\NavigationSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('public');

    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);
    $this->seed(PositionSeeder::class);
    $this->seed(NavigationSeeder::class);

    $this->admin = User::factory()->create(['role' => Role::Administrator]);

    $this->drivingJob = Position::where('key', 'driver')->firstOrFail();
    $this->helperJob = Position::where('key', 'helper')->firstOrFail();
    $this->officeJob = Position::where('key', 'office-staff')->firstOrFail();

    $this->form = [
        'first_name' => 'Marco',
        'last_name' => 'Reyes',
        'position' => 'Driver',
        'department' => 'Operations',
        'contact' => '0917 555 0101',
        'hired_on' => '2026-03-01',
    ];

    $this->register = fn (array $overrides = []) => $this->actingAs($this->admin)
        ->postJson('/api/v1/employees', [...$this->form, ...$overrides]);

    $this->apply = fn (array $overrides = []) => $this->actingAs($this->admin)
        ->postJson('/api/v1/applicants', [
            'first_name' => 'Jun',
            'last_name' => 'Abad',
            'position_applied' => 'Helper',
            'contact' => '0918 555 0202',
            ...$overrides,
        ]);
});

it('previews live crew without writes and seeds the employee default once', function (): void {
    $this->company->forceFill(['code' => 'cargorush-trucking-services'])->save();
    $default = 'Cargorush@2026';
    config(['cargo.internal_driver_sign_in' => false]);
    $driver = Employee::findOrFail(($this->register)()->assertCreated()->json('data.id'));
    $helper = Employee::findOrFail(($this->register)([
        'first_name' => 'Ana', 'contact' => '09175550102', 'position_id' => $this->helperJob->id,
    ])->assertCreated()->json('data.id'));
    $conflict = Employee::findOrFail(($this->register)([
        'first_name' => 'Gino', 'contact' => '09175550103', 'email' => $this->admin->email,
    ])->assertCreated()->json('data.id'));
    $shared = Employee::findOrFail(($this->register)([
        'first_name' => 'Lena', 'contact' => '09175550104',
    ])->assertCreated()->json('data.id'));
    $this->asCompany($this->makeCompany('Second fleet'), function (): void {
        $other = User::factory()->create(['role' => Role::Dispatcher]);
        Employee::create([...$this->form, 'user_id' => $other->id, 'employee_no' => 'EMP-9001',
            'contact' => '+63 917 555 0104', 'status' => 'active']);
    });
    $before = User::count();
    $this->artisan('cargo:preview-crew-logins')
        ->expectsOutputToContain('sign-in is disabled')
        ->expectsOutput($driver->employee_no.' driver create')
        ->expectsOutput($helper->employee_no.' helper create')
        ->expectsOutput($conflict->employee_no.' driver skip (conflict)')
        ->expectsOutput($shared->employee_no.' driver skip (conflict)')
        ->expectsOutputToContain('Would create 1 driver and 1 helper accounts.')
        ->assertSuccessful();
    $this->artisan('cargo:preview-crew-logins', ['--summary' => true])
        ->doesntExpectOutputToContain($driver->employee_no)
        ->doesntExpectOutputToContain($helper->employee_no)
        ->expectsOutputToContain('Would create 1 driver and 1 helper accounts.')
        ->assertSuccessful();
    expect(User::count())->toBe($before)
        ->and($driver->refresh()->user_id)->toBeNull()
        ->and($helper->refresh()->driver->user_id)->toBeNull();
    expect(fn () => $this->seed(LiveCrewAccountsSeeder::class))->toThrow(RuntimeException::class, 'Enable CARGO_INTERNAL_DRIVER_SIGN_IN');

    config(['cargo.internal_driver_sign_in' => true]);
    $this->artisan('db:seed', ['--class' => 'LiveCrewAccountsSeeder', '--force' => true])
        ->doesntExpectOutputToContain($default)->assertSuccessful();
    expect(User::count())->toBe($before + 2)->and($conflict->refresh()->user_id)->toBeNull()
        ->and($shared->refresh()->user_id)->toBeNull();
    foreach ([$driver, $helper] as $employee) {
        $user = $employee->refresh()->user;
        expect($user->must_change_password)->toBeTrue()
            ->and($user->temporary_password_expires_at)->toBeNull()
            ->and(Hash::check($default, $user->password))->toBeTrue();
    }
    $issued = $this->actingAs($this->admin)->postJson('/api/v1/employees/'.$helper->id.'/temporary-password')->assertOk();
    expect($issued->json('meta.credentials.password'))->toBe($default);
    $hashes = User::query()->orderBy('id')->pluck('password', 'id')->all();
    $this->seed(LiveCrewAccountsSeeder::class);
    expect(User::query()->orderBy('id')->pluck('password', 'id')->all())->toBe($hashes)
        ->and($driver->refresh()->user->temporary_password_expires_at)->toBeNull();
    $this->artisan('cargo:preview-crew-logins')->expectsOutputToContain('Existing 2.')->assertSuccessful();
});

it('updates legacy pending crew passwords once and preserves personal passwords', function (bool $viaSeeder): void {
    $this->company->forceFill(['code' => 'cargorush-trucking-services'])->save();
    config(['cargo.internal_driver_sign_in' => false]);
    $driver = Employee::findOrFail(($this->register)()->assertCreated()->json('data.id'));
    $helper = Employee::findOrFail(($this->register)([
        'first_name' => 'Ana', 'contact' => '09175550102', 'position_id' => $this->helperJob->id,
    ])->assertCreated()->json('data.id'));
    $issued = Employee::findOrFail(($this->register)([
        'first_name' => 'Ben', 'contact' => '09175550103',
    ])->assertCreated()->json('data.id'));
    $command = 'cargo:seed-crew-passwords';
    $apply = ['--apply' => true];
    $this->artisan($command, $apply)->assertFailed();
    config(['cargo.internal_driver_sign_in' => true]);
    $this->seed(LiveCrewAccountsSeeder::class);
    $this->actingAs($this->admin)->postJson('/api/v1/employees/'.$issued->id.'/temporary-password')->assertOk();
    $issuedHash = $issued->refresh()->user->password;
    $driver->refresh()->user->forceFill(['password' => 'unissued-random-secret'])->save();
    $helper->refresh()->user->forceFill(['password' => 'expired-secret', 'temporary_password_expires_at' => now()->subDay()])->save();
    $original = $driver->user->password;
    $this->artisan($command)->expectsOutputToContain('2 pending crew accounts')->assertSuccessful();
    $confirm = 'Replace these temporary passwords with the shared employee default?';
    $this->artisan($command, $apply)->expectsConfirmation($confirm, 'no')->assertFailed();
    expect($driver->user->refresh()->password)->toBe($original);
    if ($viaSeeder) {
        $command = 'db:seed';
        $apply = ['--class' => 'CrewDefaultPasswordSeeder', '--force' => true];
        expect(fn () => $this->artisan($command, [...$apply, '--no-interaction' => true])->run())
            ->toThrow(RuntimeException::class, 'interactive terminal');
    }
    $first = 'Cargorush@2026';
    $this->artisan($command, $apply)->expectsConfirmation($confirm, 'yes')
        ->doesntExpectOutputToContain($first)->expectsOutputToContain('Issued 2 temporary passwords')->assertSuccessful();
    expect($issued->user->refresh()->password)->toBe($issuedHash)
        ->and($driver->user->refresh()->password)->not->toBe($helper->refresh()->user->password);
    foreach ([$helper, $driver] as $employee) {
        expect(Hash::check($first, $employee->user->password))->toBeTrue()
            ->and($employee->user->must_change_password)->toBeTrue()
            ->and($employee->user->temporary_password_expires_at)->toBeNull();
    }
    $login = ['contact' => $driver->contact, 'password' => $first, 'device_name' => 'test-phone'];
    $this->postJson('/api/v1/driver-login', $login)->assertStatus(409)
        ->assertJsonPath('code', 'password_change_required')->assertJsonMissingPath('meta.token');
    $personal = 'personal-test-passphrase';
    $this->postJson('/api/v1/driver-login', [...$login, 'new_password' => $personal, 'new_password_confirmation' => $personal])
        ->assertCreated();
    $this->travel(61)->minutes();
    $this->artisan($command, $apply)->expectsOutputToContain('has 0 pending crew accounts')->assertSuccessful();
    $this->postJson('/api/v1/driver-login', [...$login, 'contact' => $helper->employee_no])->assertStatus(409)
        ->assertJsonPath('code', 'password_change_required');
    $this->postJson('/api/v1/driver-login', $login)->assertUnprocessable();
    $this->postJson('/api/v1/driver-login', [...$login, 'password' => $personal])->assertCreated();
})->with(['Artisan command' => false, 'default password seeder' => true]);

it('excludes inactive, privileged and mismatched crew accounts from bulk setup', function (): void {
    $this->company->forceFill(['code' => 'cargorush-trucking-services'])->save();
    config(['cargo.internal_driver_sign_in' => false]);
    $employees = collect(range(1, 4))->map(fn (int $index) => Employee::findOrFail(
        ($this->register)(['contact' => '0917555010'.$index, 'position_id' => $this->helperJob->id])->assertCreated()->json('data.id')
    ));
    config(['cargo.internal_driver_sign_in' => true]);
    $this->seed(LiveCrewAccountsSeeder::class);
    $employees->each->refresh();
    foreach ($employees as $employee) {
        $employee->user->forceFill(['password' => 'old-crew-password'])->save();
    }
    $employees[0]->forceFill(['status' => 'inactive'])->save();
    $employees[1]->user->forceFill(['developer_access' => true])->save();
    $employees[2]->user->forceFill(['role' => Role::Administrator])->save();
    $employees[3]->driver->forceFill(['status' => 'inactive'])->save();
    $this->artisan('cargo:seed-crew-passwords', ['--apply' => true])
        ->expectsOutputToContain('has 0 pending crew accounts')->assertSuccessful();
    foreach ($employees as $employee) {
        expect(Hash::check('old-crew-password', $employee->user->refresh()->password))->toBeTrue();
    }
});

it('migrates pending employee logins including expired and unissued ones without resetting personal passwords', function (): void {
    config(['cargo.internal_driver_sign_in' => true]);
    $users = collect(range(1, 7))->map(function (int $index): User {
        $id = ($this->register)(['contact' => '0917555010'.$index, 'position_id' => $this->officeJob->id,
            'email' => "employee{$index}@example.test"])->assertCreated()->json('data.id');
        $user = Employee::findOrFail($id)->user;
        $user->forceFill(['password' => 'previous-password', 'temporary_password_expires_at' => now()->subDay()])->save();

        return $user;
    });
    $users[1]->forceFill(['temporary_password_expires_at' => null])->save();
    $users[2]->forceFill(['temporary_password_expires_at' => now()->addDay()])->save();
    $users[3]->forceFill(['must_change_password' => false, 'temporary_password_expires_at' => null])->save();
    $users[4]->forceFill(['role' => Role::Administrator])->save();
    $users[5]->forceFill(['developer_access' => true])->save();
    $users[6]->employee->update(['status' => 'inactive']);
    $before = $users->pluck('password', 'id');

    $migration = require database_path('migrations/2027_01_02_000100_set_pending_employee_passwords.php');
    $migration->up();

    $users->each->refresh();
    foreach ($users->take(3) as $user) {
        expect(Hash::check('Cargorush@2026', $user->password))->toBeTrue()
            ->and($user->temporary_password_expires_at)->toBeNull()
            ->and($user->must_change_password)->toBeTrue();
    }
    expect($users->take(3)->pluck('password')->unique())->toHaveCount(3);
    foreach ($users->skip(3) as $user) {
        expect($user->password)->toBe($before[$user->id]);
    }
    $this->travel(90)->days();
    $login = ['email' => $users[0]->email, 'password' => 'Cargorush@2026', 'device_name' => 'office'];
    $this->postJson('/api/v1/login', $login)->assertStatus(409)->assertJsonMissingPath('meta.token');
    $this->postJson('/api/v1/login', [...$login, 'new_password' => 'personal-password',
        'new_password_confirmation' => 'personal-password'])->assertCreated();
    $this->postJson('/api/v1/login', $login)->assertUnprocessable();
    $this->postJson('/api/v1/login', [...$login, 'email' => $users[3]->email])->assertUnprocessable();
});

it('seeds only eligible CargoRush crew with non-expiring temporary passwords', function (): void {
    $this->company->forceFill(['code' => 'cargorush-trucking-services'])->save();
    config(['cargo.internal_driver_sign_in' => false]);
    $add = function (string $first, ?string $contact, array $fields = []): Employee {
        $grant = ($this->register)(['first_name' => $first, 'contact' => $contact, ...$fields])->assertCreated();

        return Employee::findOrFail($grant->json('data.id'));
    };
    $driver = $add('Marco', '09175550101');
    $helper = $add('Lina', '09175550102', ['position_id' => $this->helperJob->id]);
    $missing = $add('Sam', '09175550106', ['position_id' => $this->helperJob->id]);
    $missing->update(['contact' => '']);
    $missing->driver->delete();
    $shared = [$add('Jane', '09175550105'), $add('Luis', '+63 917 555 0105')];
    $skip = [
        $add('Jade', '09175550103', ['status' => 'inactive']),
        $add('Jin', '09175550104', ['position_id' => $this->officeJob->id]),
    ];
    $other = $this->makeCompany('Other company');
    $outside = $this->asCompany($other, fn () => Employee::create([
        ...$this->form, 'employee_no' => 'EMP-001', 'contact' => '09175550109', 'status' => 'active',
    ]));

    config(['cargo.internal_driver_sign_in' => true]);
    $this->seed(CrewAccountsSeeder::class);
    foreach ($skip as $employee) {
        expect($employee->refresh()->user_id)->toBeNull();
    }
    expect($this->asCompany($other, fn () => $outside->refresh()->user_id))->toBeNull();
    expect($missing->refresh()->driver)->toBeNull()
        ->and(Driver::withTrashed()->findOrFail($missing->driver_id)->user_id)->toBeNull();
    foreach ([$missing, ...$shared] as $crew) {
        $crew->refresh();
        $issued = $this->actingAs($this->admin)->postJson('/api/v1/employees/'.$crew->id.'/temporary-password')
            ->assertOk()->assertJsonPath('data.employee_number_login', true);
        $login = ['contact' => strtolower($crew->employee_no), 'device_name' => 'phone', 'password' => $issued->json('meta.credentials.password')];
        $this->postJson('/api/v1/driver-login', $login)->assertStatus(409)->assertJsonMissingPath('meta.token');
        if ($crew->contact) {
            $this->postJson('/api/v1/driver-login', [...$login, 'contact' => $crew->contact])->assertUnprocessable();
        }
        $this->postJson('/api/v1/driver-login', [...$login, 'new_password' => 'my new personal passphrase',
            'new_password_confirmation' => 'my new personal passphrase'])->assertCreated()->assertJsonPath('data.id', $crew->user_id);
    }
    expect($driver->refresh()->user->role)->toBe('driver')
        ->and($helper->refresh()->user->role)->toBe('helper')
        ->and($helper->driver->user_id)->toBe($helper->user_id)
        ->and($helper->user->must_change_password)->toBeTrue()
        ->and($helper->user->temporary_password_expires_at)->toBeNull();

    $path = '/api/v1/employees/'.$helper->id;
    $this->actingAs($this->admin)->getJson($path)->assertOk()->assertJsonPath('data.password_setup', 'pending');
    $this->actingAs($helper->user)->getJson('/api/v1/navigation')->assertUnauthorized();
    $this->travel(2)->days();
    $issued = $this->actingAs($this->admin)->postJson($path.'/temporary-password')
        ->assertOk()->assertJsonPath('data.password_setup', 'pending');
    $credentials = ['contact' => $helper->contact, 'device_name' => 'mobile', 'password' => $issued->json('meta.credentials.password')];
    $this->postJson('/api/v1/driver-login', $credentials)->assertStatus(409);
    $this->postJson('/api/v1/driver-login', [...$credentials, 'new_password' => 'a new helper passphrase',
        'new_password_confirmation' => 'a new helper passphrase'])->assertCreated();
    $hash = $helper->user->refresh()->password;
    $count = User::count();
    $this->seed(CrewAccountsSeeder::class);
    expect(User::count())->toBe($count)
        ->and($helper->refresh()->user->password)->toBe($hash)
        ->and($helper->user->must_change_password)->toBeFalse()
        ->and($helper->user->tokens()->count())->toBe(1);
});

it('keeps email and contact sign-in on a single account and protects privileged logins', function (): void {
    config(['cargo.internal_driver_sign_in' => true]);
    $email = 'employee@example.test';
    $grant = ($this->register)(['position_id' => $this->officeJob->id, 'email' => $email])
        ->assertCreated()->assertJsonPath('meta.credentials.email', $email);
    $employee = Employee::findOrFail($grant->json('data.id'));
    $credentials = ['device_name' => 'phone', 'password' => $grant->json('meta.credentials.password')];
    $this->postJson('/api/v1/login', [...$credentials, 'email' => $email])->assertStatus(409);
    $this->postJson('/api/v1/driver-login', [...$credentials, 'contact' => '09175550101'])->assertStatus(409);
    $employee->user->forceFill(['role' => Role::Administrator])->save();
    $this->actingAs($this->admin)->postJson('/api/v1/employees/'.$employee->id.'/temporary-password')->assertForbidden();
    $this->actingAs($this->admin)->getJson('/api/v1/employees/'.$employee->id)->assertJsonPath('data.can_reset_password', false);
});

it('requires at least eight characters when replacing a temporary crew password', function (): void {
    config(['cargo.internal_driver_sign_in' => true]);
    $grant = ($this->register)(['position_id' => $this->helperJob->id])->assertCreated();
    $login = ['contact' => '09175550101', 'device_name' => 'phone', 'password' => $grant->json('meta.credentials.password')];
    $this->postJson('/api/v1/driver-login', [...$login, 'new_password' => 'abcdefg', 'new_password_confirmation' => 'abcdefg'])
        ->assertUnprocessable()->assertJsonValidationErrors('new_password')->assertJsonMissingPath('meta.token');
    $this->postJson('/api/v1/driver-login', [...$login, 'new_password' => 'abcdefgh', 'new_password_confirmation' => 'abcdefgh'])
        ->assertCreated()->assertJsonStructure(['meta' => ['token']]);
    $this->postJson('/api/v1/driver-login', [...$login, 'password' => 'abcdefgh'])->assertCreated();
});

it('requires a unique personal password before an office employee can sign in', function (): void {
    config(['cargo.internal_driver_sign_in' => true]);
    $grant = ($this->register)(['position_id' => $this->officeJob->id])
        ->assertCreated()->assertJsonPath('data.role', 'employee')->assertJsonPath('data.password_setup', 'pending');
    $employee = Employee::findOrFail($grant->json('data.id'));
    $login = ['contact' => '09175550101', 'device_name' => 'office', 'password' => $grant->json('meta.credentials.password')];
    $this->getJson('/api/v1/employees/'.$employee->id)->assertOk()->assertJsonMissingPath('meta.credentials')
        ->assertJsonPath('data.can_reset_password', true);
    $path = '/api/v1/driver-login';
    $personal = 'my new office passphrase';
    $this->postJson($path, [...$login, 'new_password' => $personal, 'new_password_confirmation' => 'mismatch'])
        ->assertUnprocessable()->assertJsonValidationErrors('new_password');
    $this->postJson($path, [...$login, 'new_password' => $login['password'], 'new_password_confirmation' => $login['password']])
        ->assertUnprocessable()->assertJsonValidationErrors('new_password');
    expect($employee->user->tokens()->count())->toBe(0);
    $this->postJson($path, [...$login, 'new_password' => $personal, 'new_password_confirmation' => $personal])
        ->assertCreated()->assertJsonPath('data.permissions', [])->assertJsonPath('data.can_access_payroll', true);
    $this->postJson($path, $login)->assertUnprocessable();
    $this->postJson($path, [...$login, 'password' => $personal])->assertCreated();
    expect($employee->user->refresh()->temporary_password_expires_at)->toBeNull()
        ->and($employee->user->must_change_password)->toBeFalse();
});

it('prevents employees from reusing the shared default through password changes or reset links', function (): void {
    config(['cargo.internal_driver_sign_in' => true]);
    $email = 'staff@example.test';
    $grant = ($this->register)(['position_id' => $this->officeJob->id, 'email' => $email])->assertCreated();
    $user = Employee::findOrFail($grant->json('data.id'))->user;
    $user->forceFill(['password' => 'my personal passphrase', 'must_change_password' => false])->save();
    $default = ['password' => 'Cargorush@2026', 'password_confirmation' => 'Cargorush@2026'];

    $this->actingAs($user)->postJson('/api/v1/me/password', [...$default, 'current_password' => 'my personal passphrase'])
        ->assertUnprocessable()->assertJsonValidationErrors('password');
    $this->postJson('/api/v1/reset-password', [...$default, 'email' => $email, 'token' => Password::broker()->createToken($user)])
        ->assertUnprocessable()->assertJsonValidationErrors('password');
    expect(Hash::check('my personal passphrase', $user->refresh()->password))->toBeTrue();
});

it('keeps the default valid until changed and revokes sessions when HR resets a personal password', function (): void {
    config(['cargo.internal_driver_sign_in' => true]);
    $grant = ($this->register)()->assertCreated()->assertJsonPath('meta.credentials.password', 'Cargorush@2026')
        ->assertJsonPath('meta.credentials.expires_at', null);
    $employee = Employee::findOrFail($grant->json('data.id'));
    $login = ['contact' => '09175550101', 'device_name' => 'phone', 'password' => 'Cargorush@2026'];
    $path = '/api/v1/employees/'.$employee->id;
    $this->travel(90)->days();
    $this->postJson('/api/v1/driver-login', $login)->assertStatus(409)->assertJsonMissingPath('meta.token');
    $this->actingAs($this->admin)->getJson($path)->assertOk()->assertJsonPath('data.password_setup', 'pending');
    $personal = 'a new personal passphrase';
    $this->postJson('/api/v1/driver-login', [...$login,
        'new_password' => $personal, 'new_password_confirmation' => $personal])->assertCreated();
    expect($employee->user->tokens()->count())->toBe(1);
    $this->actingAs($this->admin)->postJson($path.'/temporary-password')->assertOk()
        ->assertJsonPath('data.password_setup', 'pending')->assertJsonPath('meta.credentials.password', 'Cargorush@2026')
        ->assertJsonPath('meta.credentials.expires_at', null);
    expect($employee->user->tokens()->count())->toBe(0);
    $this->postJson('/api/v1/driver-login', [...$login, 'password' => $personal])->assertUnprocessable();
    $this->travel(90)->days();
    $this->postJson('/api/v1/driver-login', $login)->assertStatus(409)->assertJsonMissingPath('meta.token');
});

it('skips inactive and duplicate contacts and blocks deactivated logins', function (): void {
    config(['cargo.internal_driver_sign_in' => true]);
    $grant = ($this->register)(['position_id' => $this->officeJob->id])->assertCreated();
    $employee = Employee::findOrFail($grant->json('data.id'));
    $duplicate = ($this->register)(['first_name' => 'Lina', 'position_id' => $this->officeJob->id, 'contact' => '+639175550101'])
        ->assertCreated()->assertJsonMissingPath('meta.credentials')->assertJsonPath('data.has_account', false);
    $this->postJson('/api/v1/employees/'.$duplicate->json('data.id').'/driver-login')->assertUnprocessable();
    ($this->register)(['first_name' => 'Jade', 'status' => 'inactive', 'contact' => '09175550102'])
        ->assertCreated()->assertJsonMissingPath('meta.credentials');
    $employee->update(['status' => 'inactive']);
    $this->postJson('/api/v1/driver-login', ['contact' => '09175550101', 'device_name' => 'phone',
        'password' => $grant->json('meta.credentials.password')])->assertUnprocessable();
    $this->actingAs($this->admin)->postJson('/api/v1/employees/'.$employee->id.'/temporary-password')->assertUnprocessable();
});

it('matches a crew mobile stored without the leading zero and keeps shared numbers ambiguous', function (): void {
    $this->company->forceFill(['code' => 'cargorush-trucking-services'])->save();
    config(['cargo.internal_driver_sign_in' => true]);
    $grant = ($this->register)(['contact' => '9175550101', 'position_id' => $this->helperJob->id])->assertCreated();
    $employee = Employee::findOrFail($grant->json('data.id'));
    $login = ['device_name' => 'crew-phone', 'password' => $grant->json('meta.credentials.password')];
    foreach (['09175550101', '+63 917 555 0101', '9175550101'] as $number) {
        $this->postJson('/api/v1/driver-login', [...$login, 'contact' => $number])
            ->assertStatus(409)->assertJsonPath('code', 'password_change_required')->assertJsonMissingPath('meta.token');
    }
    $this->postJson('/api/v1/driver-login', [...$login, 'contact' => '09175550101', 'password' => 'incorrect'])
        ->assertJsonValidationErrors('contact')->assertJsonMissingPath('meta.token');
    $personal = 'personal fixture passphrase';
    $this->postJson('/api/v1/driver-login', [...$login, 'contact' => '09175550101',
        'new_password' => $personal, 'new_password_confirmation' => $personal])
        ->assertCreated()->assertJsonPath('data.id', $employee->user_id)->assertJsonStructure(['meta' => ['token']]);
    $this->travel(1)->minute();
    $login['password'] = $personal;
    $this->postJson('/api/v1/driver-login', [...$login, 'contact' => '09175550101'])
        ->assertCreated()->assertJsonPath('data.id', $employee->user_id);

    ($this->register)(['first_name' => 'Lina', 'contact' => '+63 917 555 0101', 'position_id' => $this->helperJob->id])
        ->assertCreated()->assertJsonPath('data.has_account', true);
    $this->postJson('/api/v1/driver-login', [...$login, 'contact' => '09175550101'])
        ->assertJsonValidationErrors('contact')->assertJsonMissingPath('meta.token');
    $this->postJson('/api/v1/driver-login', [...$login, 'contact' => $employee->employee_no])
        ->assertCreated()->assertJsonPath('data.id', $employee->user_id);
});

it('enables helper contact sign-in for personal payroll without driver permissions', function (): void {
    config(['cargo.internal_driver_sign_in' => true]);
    $grant = ($this->register)(['position_id' => $this->helperJob->id])
        ->assertCreated()->assertJsonPath('data.role', 'helper')->assertJsonPath('data.password_setup', 'pending');
    $employee = Employee::findOrFail($grant->json('data.id'));
    expect($employee->driver->isHelper())->toBeTrue()
        ->and($employee->driver->user_id)->toBe($grant->json('data.user_id'));

    $credentials = ['contact' => '+63 917 555 0101', 'device_name' => 'pixel-9', 'password' => $grant->json('meta.credentials.password')];
    $this->postJson('/api/v1/driver-login', $credentials)->assertStatus(409)->assertJsonMissingPath('meta.token');
    expect($employee->user->tokens()->count())->toBe(0);
    $personal = 'my personal passphrase';
    $this->postJson('/api/v1/driver-login', [...$credentials, 'new_password' => $personal, 'new_password_confirmation' => $personal])->assertCreated()
        ->assertJsonPath('data.id', $employee->user_id)
        ->assertJsonPath('data.role', 'helper')
        ->assertJsonPath('data.permissions', [])
        ->assertJsonPath('data.can_access_payroll', true)
        ->assertJsonPath('data.has_fleet_trips', false)
        ->assertJsonPath('data.can_manage_delivery_stores', false);

    $credentials['password'] = $personal;
    $employee->update(['position_id' => $this->officeJob->id]);
    $this->postJson('/api/v1/driver-login', $credentials)->assertUnprocessable();
});

it('lists unlinked company administrators in People and keeps employee records separate', function (): void {
    $secondAdmin = User::factory()->create(['role' => Role::Administrator, 'name' => 'Second Admin']);
    $linkedAdmin = User::factory()->create(['role' => Role::Administrator]);
    $customer = User::factory()->create(['role' => Role::Customer]);
    $otherCompany = Company::create(['name' => 'Another Carrier', 'code' => 'another-carrier']);
    $otherAdmin = User::factory()->create(['company_id' => $otherCompany->id]);
    $employee = ($this->register)()->assertCreated()->json('data');
    Employee::findOrFail($employee['id'])->update(['user_id' => $linkedAdmin->id]);

    $url = '/api/v1/employees/unlinked-logins';
    $response = $this->actingAs($this->admin)->getJson($url)->assertOk()
        ->assertJsonFragment(['id' => $this->admin->id, 'name' => $this->admin->name])
        ->assertJsonFragment(['id' => $secondAdmin->id, 'name' => $secondAdmin->name])
        ->assertJsonMissing(['id' => $linkedAdmin->id])
        ->assertJsonMissing(['id' => $customer->id])
        ->assertJsonMissing(['id' => $otherAdmin->id]);

    $this->getJson($url.'?per_page=1')->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.total', count($response->json('data')));
    $this->getJson('/api/v1/employees')->assertOk()->assertJsonCount(1, 'data');
});

describe('registering an employee', function (): void {
    it('keeps the blood type and religion, and changes them on an edit', function (): void {
        $id = ($this->register)(['blood_type' => 'O+', 'religion' => 'Roman Catholic'])
            ->assertCreated()
            ->assertJsonPath('data.blood_type', 'O+')
            ->assertJsonPath('data.religion', 'Roman Catholic')
            ->json('data.id');

        $this->actingAs($this->admin)
            ->patchJson("/api/v1/employees/$id", ['blood_type' => 'AB-', 'religion' => 'Iglesia ni Cristo'])
            ->assertOk()
            ->assertJsonPath('data.blood_type', 'AB-')
            ->assertJsonPath('data.religion', 'Iglesia ni Cristo');
    });

    it('leaves the blood type and religion blank when not given', function (): void {
        ($this->register)()
            ->assertCreated()
            ->assertJsonPath('data.blood_type', null)
            ->assertJsonPath('data.religion', null);
    });

    it('refuses a blood type that is not one of the eight', function (): void {
        ($this->register)(['blood_type' => 'C+'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('blood_type');
    });

    it('clears an optional detail emptied on an edit, and leaves the rest alone', function (): void {
        $id = ($this->register)([
            'email' => 'elena@example.ph',
            'religion' => 'Roman Catholic',
            'blood_type' => 'O+',
            'address' => 'Toril, Davao City',
        ])->assertCreated()->json('data.id');

        $this->actingAs($this->admin)
            ->post("/api/v1/employees/$id", [
                '_method' => 'PATCH',
                'email' => '',
                'religion' => '',
                'blood_type' => '',
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.email', null)
            ->assertJsonPath('data.religion', null)
            ->assertJsonPath('data.blood_type', null)
            ->assertJsonPath('data.address', 'Toril, Davao City');
    });

    it('refuses a religion that is not on the list', function (): void {
        ($this->register)(['religion' => 'Pastafarian'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('religion');
    });

    it('allocates a payroll number when the office has none to give', function (): void {
        $response = ($this->register)()->assertCreated();

        expect($response->json('data.employee_no'))->toBe('EMP-0001');
        expect($response->json('data.full_name'))->toBe('Marco Reyes');
        expect($response->json('data.has_account'))->toBeFalse();
    });

    it('does not reissue a number that has been on a payslip', function (): void {
        $first = ($this->register)()->json('data.id');
        Employee::findOrFail($first)->delete();

        $second = ($this->register)(['first_name' => 'Ana'])->assertCreated();

        expect($second->json('data.employee_no'))->not->toBe('EMP-0001');
    });

    it('keeps the photograph and hands back a URL to read it with', function (): void {
        $response = $this->actingAs($this->admin)->post('/api/v1/employees', [
            ...$this->form,
            'photo' => UploadedFile::fake()->create('marco.jpg', 120, 'image/jpeg'),
        ])->assertCreated();

        expect($response->json('data.photo_url'))->not->toBeNull();
        expect(Storage::disk('public')->allFiles('people/employees'))->toHaveCount(1);
    });

    it('leaves the photograph alone on an edit that does not send one', function (): void {
        $id = $this->actingAs($this->admin)->post('/api/v1/employees', [
            ...$this->form,
            'photo' => UploadedFile::fake()->create('marco.jpg', 120, 'image/jpeg'),
        ])->json('data.id');

        $before = Employee::findOrFail($id)->photo_path;

        $this->actingAs($this->admin)
            ->patchJson("/api/v1/employees/$id", ['position' => 'Senior Driver'])
            ->assertOk();

        expect(Employee::findOrFail($id)->photo_path)->toBe($before);
    });

    describe('the driver details', function (): void {
        it('asks for no licence when the job does not drive', function (): void {
            $response = ($this->register)(['position_id' => $this->officeJob->id])->assertCreated();

            expect($response->json('data.position_drives'))->toBeFalse()
                ->and($response->json('data.driver_id'))->toBeNull()
                ->and($response->json('data.licence_no'))->toBeNull()
                ->and(Driver::count())->toBe(0);
        });

        it('opens a driver record for a new hire who drives', function (): void {
            $payload = [
                ...$this->form,
                'position_id' => $this->drivingJob->id,
                'licence_no' => 'N01-23-456789',
                'licence_expiry' => '2029-01-01',
            ];
            unset($payload['contact']);

            ($this->register)(['position_id' => $this->officeJob->id, 'contact' => null])
                ->assertUnprocessable()->assertJsonValidationErrors('contact');

            $response = $this->actingAs($this->admin)->postJson('/api/v1/employees', $payload)
                ->assertCreated()->assertJsonPath('data.contact', '');

            expect($response->json('data.position_drives'))->toBeTrue()
                ->and($response->json('data.driver_id'))->not->toBeNull()
                ->and($response->json('data.licence_no'))->toBe('N01-23-456789');

            $driver = Driver::firstOrFail();

            expect($driver->name)->toBe('Marco Reyes')
                ->and($driver->licence_no)->toBe('N01-23-456789')
                ->and($driver->status->value)->toBe('available');
        });

        it('refuses to register a driver with no licence', function (): void {
            ($this->register)(['position_id' => $this->drivingJob->id])
                ->assertStatus(422)
                ->assertJsonValidationErrors(['licence_no', 'licence_expiry']);

            expect(Employee::count())->toBe(0);
        });

        it('links the record that licence already belongs to, rather than opening a second', function (): void {
            $existing = Driver::create([
                'name' => 'Marco Reyes',
                'licence_no' => 'N01-23-456789',
                'licence_expiry' => '2027-01-01',
                'trips_completed' => 412,
            ]);

            $response = ($this->register)([
                'position_id' => $this->drivingJob->id,
                'licence_no' => 'N01-23-456789',
                'licence_expiry' => '2029-01-01',
            ])->assertCreated();

            expect(Driver::count())->toBe(1)
                ->and($response->json('data.driver_id'))->toBe($existing->id);

            expect($existing->refresh()->trips_completed)->toBe(412)
                ->and($existing->licence_expiry->toDateString())->toBe('2029-01-01');
        });

        it('refuses one licence on two employees', function (): void {
            ($this->register)([
                'position_id' => $this->drivingJob->id,
                'licence_no' => 'N01-23-456789',
                'licence_expiry' => '2029-01-01',
            ])->assertCreated();

            ($this->register)([
                'first_name' => 'Someone',
                'position_id' => $this->drivingJob->id,
                'licence_no' => 'N01-23-456789',
                'licence_expiry' => '2029-01-01',
            ])
                ->assertStatus(422)
                ->assertJsonValidationErrors('licence_no');

            expect(Driver::count())->toBe(1);
        });

        it('treats a helper as somebody who needs a driver record', function (): void {
            ($this->register)([
                'position_id' => $this->helperJob->id,
                'licence_no' => 'N02-23-456789',
                'licence_expiry' => '2029-01-01',
            ])->assertCreated();

            expect(Driver::count())->toBe(1);
        });

        it('opens the record when somebody is moved into a driving job', function (): void {
            $id = ($this->register)(['position_id' => $this->officeJob->id])->json('data.id');

            expect(Driver::count())->toBe(0);

            $this->actingAs($this->admin)->patchJson("/api/v1/employees/$id", [
                'position_id' => $this->drivingJob->id,
                'licence_no' => 'N03-23-456789',
                'licence_expiry' => '2029-01-01',
            ])->assertOk();

            expect(Driver::count())->toBe(1)
                ->and(Employee::findOrFail($id)->driver_id)->not->toBeNull();
        });

        it('does not demand the licence again on an edit that changes something else', function (): void {
            $id = ($this->register)([
                'position_id' => $this->drivingJob->id,
                'licence_no' => 'N01-23-456789',
                'licence_expiry' => '2029-01-01',
            ])->json('data.id');

            $this->actingAs($this->admin)
                ->patchJson("/api/v1/employees/$id", ['contact' => '0917 555 9999'])
                ->assertOk();

            expect(Driver::firstOrFail()->licence_no)->toBe('N01-23-456789');
        });

        it('ignores a licence sent for a job that does not drive', function (): void {
            ($this->register)([
                'position_id' => $this->officeJob->id,
                'licence_no' => 'N09-99-999999',
                'licence_expiry' => '2029-01-01',
            ])->assertCreated();

            expect(Driver::count())->toBe(0);
        });
    });

    it('reports headcount and who still has no login', function (): void {
        ($this->register)();
        ($this->register)(['first_name' => 'Ana', 'position' => 'Dispatcher']);

        $overview = $this->actingAs($this->admin)
            ->getJson('/api/v1/employees/overview')
            ->assertOk();

        expect($overview->json('data.headcount'))->toBe(2);
        expect($overview->json('data.without_account'))->toBe(2);
        expect($overview->json('data.by_position'))->toHaveCount(2);
    });

    it('counts duplicate names once in headcount and preserves the original roster records', function (): void {
        ($this->register)(['last_name' => 'Cedeño,', 'birth_date' => '1990-01-02'])->assertCreated();
        ($this->register)(['first_name' => 'marco', 'last_name' => 'CEDENO', 'position' => 'Helper', 'status' => 'inactive'])
            ->assertCreated();
        ($this->register)(['first_name' => 'Ana', 'birth_date' => '1991-02-03'])->assertCreated();
        ($this->register)(['first_name' => 'Ana', 'birth_date' => '1992-02-03', 'status' => 'inactive'])->assertCreated();

        $this->actingAs($this->admin)
            ->getJson('/api/v1/employees/overview')
            ->assertOk()
            ->assertJsonPath('data.headcount', 3)
            ->assertJsonPath('data.active', 2)
            ->assertJsonPath('data.inactive', 1)
            ->assertJsonPath('data.without_account', 4);

        $this->getJson('/api/v1/employees')->assertOk()->assertJsonCount(4, 'data');
    });
});

describe('giving an employee a login', function (): void {
    beforeEach(function (): void {
        $this->employee = Employee::findOrFail(($this->register)()->json('data.id'));

        $this->giveAccount = fn (array $overrides = []) => $this->actingAs($this->admin)
            ->postJson("/api/v1/employees/{$this->employee->id}/account", [
                'email' => 'marco@cargorush.ph',
                'role' => Role::Driver->value,
                ...$overrides,
            ]);
    });

    it('creates the account and returns the credentials once', function (): void {
        $response = ($this->giveAccount)()->assertCreated();

        expect($response->json('data.has_account'))->toBeTrue();
        expect($response->json('data.role'))->toBe('driver');
        expect($response->json('meta.credentials.email'))->toBe('marco@cargorush.ph');
        expect($response->json('meta.credentials.password'))->toBe('Cargorush@2026');
        $this->getJson("/api/v1/employees/{$this->employee->id}")->assertJsonMissingPath('meta.credentials');
    });

    it('lets the new account sign in', function (): void {
        $grant = ($this->giveAccount)();
        $credentials = ['email' => 'marco@cargorush.ph', 'password' => $grant->json('meta.credentials.password'), 'device_name' => 'pixel-8'];
        $this->postJson('/api/v1/login', $credentials)->assertStatus(409)->assertJsonPath('code', 'password_change_required');
        $this->postJson('/api/v1/login', [...$credentials, 'new_password' => 'sufficiently long phrase', 'new_password_confirmation' => 'sufficiently long phrase'])->assertCreated();
        $this->postJson('/api/v1/login', $credentials)->assertUnprocessable();
    });

    it('lets the office enable contact sign-in for an active HR driver without a fleet record', function (): void {
        config(['cargo.internal_driver_sign_in' => true]);
        $employee = $this->employee;
        $credentials = [
            'contact' => '+63 917 555 0101',
            'name' => 'Marco Reyes',
            'device_name' => 'pixel-8',
        ];
        $this->postJson('/api/v1/driver-login', $credentials)->assertUnprocessable();

        $grant = $this->actingAs($this->admin)->postJson("/api/v1/employees/{$employee->id}/driver-login");
        $grant->assertCreated()
            ->assertJsonPath('data.has_account', true)
            ->assertJsonPath('data.internal_driver_login', true)
            ->assertJsonPath('data.account_email', null)
            ->assertJsonStructure(['meta' => ['credentials' => ['password', 'expires_at']]]);

        $this->postJson('/api/v1/driver-login', [...$credentials, 'password' => $grant->json('meta.credentials.password'),
            'new_password' => 'driver personal password', 'new_password_confirmation' => 'driver personal password'])
            ->assertCreated()
            ->assertJsonPath('data.role', 'driver')
            ->assertJsonPath('data.id', $grant->json('data.user_id'));

        $this->actingAs($this->admin)->postJson("/api/v1/employees/{$employee->id}/driver-login")
            ->assertUnprocessable();
    });

    it('refuses an address that already belongs to somebody', function (): void {
        ($this->giveAccount)(['email' => $this->admin->email])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    });

    it('refuses a second account for the same employee', function (): void {
        ($this->giveAccount)()->assertCreated();

        ($this->giveAccount)(['email' => 'marco2@cargorush.ph'])->assertStatus(422);
    });

    it('will not make a member of staff a customer account', function (): void {
        ($this->giveAccount)(['role' => Role::Customer->value])
            ->assertStatus(422)
            ->assertJsonValidationErrors('role');
    });

    it('gives the linked driver the same login, so the handset can reach them', function (): void {
        $driver = Driver::create([
            'name' => 'Marco Reyes',
            'licence_no' => 'N01-23-456789',
            'licence_expiry' => '2029-01-01',
        ]);

        $this->employee->update(['driver_id' => $driver->id]);

        ($this->giveAccount)()->assertCreated();

        expect($driver->refresh()->user_id)->toBe($this->employee->refresh()->user_id);
    });

    it('carries a name correction through to the account', function (): void {
        ($this->giveAccount)();

        $this->actingAs($this->admin)
            ->patchJson("/api/v1/employees/{$this->employee->id}", ['last_name' => 'Reyes-Cruz'])
            ->assertOk();

        expect($this->employee->refresh()->user->name)->toBe('Marco Reyes-Cruz');
    });
});

describe('role and module assignment', function (): void {
    beforeEach(function (): void {
        $this->employee = Employee::findOrFail(($this->register)()->json('data.id'));

        $grant = $this->actingAs($this->admin)->postJson("/api/v1/employees/{$this->employee->id}/account", [
            'email' => 'ana@cargorush.ph',
            'role' => Role::Dispatcher->value,
        ])->assertCreated();

        $this->actingAs($this->employee->refresh()->user)->getJson('/api/v1/navigation')->assertUnauthorized();
        $this->postJson('/api/v1/login', [
            'email' => 'ana@cargorush.ph',
            'password' => $grant->json('meta.credentials.password'),
            'new_password' => 'new dispatcher passphrase',
            'new_password_confirmation' => 'new dispatcher passphrase',
            'device_name' => 'dispatcher',
        ])->assertCreated();

        $this->employee->refresh();
    });

    it('lists what the role allows and says the menu is not customised yet', function (): void {
        $state = $this->actingAs($this->admin)
            ->getJson("/api/v1/employees/{$this->employee->id}/modules")
            ->assertOk();

        expect($state->json('data.role'))->toBe('dispatcher');
        expect($state->json('data.customised'))->toBeFalse();

        $keys = collect($state->json('data.available'))->pluck('key');
        expect($keys)->toContain('trips');
        expect($keys)->not->toContain('pricing');
    });

    it('narrows the sidebar to the modules assigned', function (): void {
        $this->actingAs($this->admin)
            ->putJson("/api/v1/employees/{$this->employee->id}/modules", [
                'modules' => ['dashboard', 'trips'],
            ])
            ->assertOk();

        $nav = $this->actingAs($this->employee->user)
            ->getJson('/api/v1/navigation')
            ->assertOk();

        expect(collect($nav->json('data'))->pluck('key')->all())->toBe(['dashboard', 'trips']);
    });

    it('cannot widen past what the role allows', function (): void {
        $response = $this->actingAs($this->admin)
            ->putJson("/api/v1/employees/{$this->employee->id}/modules", [
                'modules' => ['dashboard', 'pricing', 'employees'],
            ])
            ->assertOk();

        expect($response->json('data.assigned'))->toBe(['dashboard']);
        expect($response->json('meta.rejected'))->toEqualCanonicalizing(['pricing', 'employees']);

        $nav = $this->actingAs($this->employee->user)->getJson('/api/v1/navigation');

        expect(collect($nav->json('data'))->pluck('key')->all())->toBe(['dashboard']);
    });

    it('restores the full role menu when the assignment is cleared', function (): void {
        $this->actingAs($this->admin)->putJson("/api/v1/employees/{$this->employee->id}/modules", [
            'modules' => ['dashboard'],
        ]);

        $response = $this->actingAs($this->admin)
            ->putJson("/api/v1/employees/{$this->employee->id}/modules", ['modules' => []])
            ->assertOk();

        expect($response->json('data.customised'))->toBeFalse();

        $nav = $this->actingAs($this->employee->user)->getJson('/api/v1/navigation');

        expect(count($nav->json('data')))->toBeGreaterThan(1);
    });

    it('clears a stale assignment when the role changes', function (): void {
        $this->actingAs($this->admin)->putJson("/api/v1/employees/{$this->employee->id}/modules", [
            'modules' => ['dashboard', 'trips'],
        ]);

        $this->actingAs($this->admin)
            ->postJson("/api/v1/employees/{$this->employee->id}/role", ['role' => Role::Accountant->value])
            ->assertOk();

        expect(DB::table('user_modules')->where('user_id', $this->employee->user_id)->count())->toBe(0);

        $nav = $this->actingAs($this->employee->user->refresh())->getJson('/api/v1/navigation');

        expect(collect($nav->json('data'))->pluck('key'))->toContain('pricing');
    });

    it('refuses to assign modules to an employee with no account', function (): void {
        $other = Employee::findOrFail(($this->register)(['first_name' => 'Nobody'])->json('data.id'));

        $this->actingAs($this->admin)
            ->putJson("/api/v1/employees/{$other->id}/modules", ['modules' => ['dashboard']])
            ->assertStatus(422);
    });
});

describe('the applicant pipeline', function (): void {
    it('takes an application, defaulting the date to today', function (): void {
        $response = ($this->apply)()->assertCreated();

        expect($response->json('data.stage'))->toBe('applied');
        expect($response->json('data.applied_on'))->toBe(now()->toDateString());
        expect($response->json('data.open'))->toBeTrue();
    });

    it('keeps the CV and hands back a URL', function (): void {
        $response = $this->actingAs($this->admin)->post('/api/v1/applicants', [
            'first_name' => 'Jun',
            'last_name' => 'Abad',
            'position_applied' => 'Helper',
            'contact' => '0918 555 0202',
            'resume' => UploadedFile::fake()->create('jun-abad-cv.pdf', 200, 'application/pdf'),
        ])->assertCreated();

        expect($response->json('data.resume_url'))->not->toBeNull();
    });

    it('stamps the decision date when a stage moves', function (): void {
        $id = ($this->apply)()->json('data.id');

        $response = $this->actingAs($this->admin)
            ->postJson("/api/v1/applicants/$id/stage", ['stage' => 'interview'])
            ->assertOk();

        expect($response->json('data.stage'))->toBe('interview');
        expect($response->json('data.stage_label'))->toBe('Interview');
        expect($response->json('data.decided_at'))->not->toBeNull();
    });

    it('refuses to reach hired through a stage change', function (): void {
        $id = ($this->apply)()->json('data.id');

        $this->actingAs($this->admin)
            ->postJson("/api/v1/applicants/$id/stage", ['stage' => 'hired'])
            ->assertStatus(422);
    });

    it('shows every stage in the pipeline, including the empty ones', function (): void {
        ($this->apply)();

        $pipeline = $this->actingAs($this->admin)
            ->getJson('/api/v1/applicants/pipeline')
            ->assertOk();

        expect($pipeline->json('data.stages'))->toHaveCount(6);
        expect($pipeline->json('data.open'))->toBe(1);
    });

    it('counts only the open applications on the nav badge', function (): void {
        ($this->apply)();
        $rejected = ($this->apply)(['first_name' => 'Someone'])->json('data.id');

        $this->actingAs($this->admin)
            ->postJson("/api/v1/applicants/$rejected/stage", ['stage' => 'rejected']);

        $nav = $this->actingAs($this->admin)->getJson('/api/v1/navigation');
        $row = collect($nav->json('data'))->firstWhere('key', 'applicants');

        expect($row['badge'])->toBe(1);
    });
});

describe('hiring an applicant', function (): void {
    it('builds the employee record from the application', function (): void {
        $id = ($this->apply)(['email' => 'jun@example.ph', 'address' => 'Toril, Davao City'])
            ->json('data.id');

        $response = $this->actingAs($this->admin)
            ->postJson("/api/v1/applicants/$id/hire", ['amount_cents' => 1_800_000])
            ->assertCreated();

        expect($response->json('data.full_name'))->toBe('Jun Abad');
        expect($response->json('data.position'))->toBe('Helper');
        expect($response->json('data.email'))->toBe('jun@example.ph');
        expect($response->json('data.amount_cents'))->toBe(1_800_000);
        expect($response->json('data.employee_no'))->toBe('EMP-0001');
    });

    it('pays a hire with no stated figure from the job’s rate card, on their tier', function (): void {
        $this->helperJob->update([
            'pay_basis' => 'monthly',
            'probationary_amount_cents' => 1_500_000,
            'regular_amount_cents' => 1_700_000,
        ]);

        $id = ($this->apply)()->json('data.id');

        $response = $this->actingAs($this->admin)
            ->postJson("/api/v1/applicants/$id/hire", [
                'position_id' => $this->helperJob->id,
                'employment_type' => 'probationary',
            ])
            ->assertCreated();

        expect($response->json('data.position_id'))->toBe($this->helperJob->id);
        expect($response->json('data.position'))->toBe($this->helperJob->name);
        expect($response->json('data.amount_cents'))->toBe(1_500_000);
    });

    it('leaves a hire with neither a job nor a figure off payroll rather than on ₱0', function (): void {
        $id = ($this->apply)()->json('data.id');

        $employeeId = $this->actingAs($this->admin)
            ->postJson("/api/v1/applicants/$id/hire")
            ->assertCreated()
            ->json('data.id');

        expect(Employee::findOrFail($employeeId)->contractOn())->toBeNull();
    });

    it('closes the application and points it at the new employee', function (): void {
        $id = ($this->apply)()->json('data.id');

        $employeeId = $this->actingAs($this->admin)
            ->postJson("/api/v1/applicants/$id/hire")
            ->json('data.id');

        $applicant = Applicant::findOrFail($id);

        expect($applicant->stage->value)->toBe('hired');
        expect($applicant->employee_id)->toBe($employeeId);
        expect($applicant->decided_at)->not->toBeNull();
    });

    it('carries the photograph across without duplicating the file', function (): void {
        $id = $this->actingAs($this->admin)->post('/api/v1/applicants', [
            'first_name' => 'Jun',
            'last_name' => 'Abad',
            'position_applied' => 'Helper',
            'contact' => '0918 555 0202',
            'photo' => UploadedFile::fake()->create('jun.jpg', 120, 'image/jpeg'),
        ])->json('data.id');

        $this->actingAs($this->admin)->postJson("/api/v1/applicants/$id/hire")->assertCreated();

        expect(Storage::disk('public')->allFiles('people'))->toHaveCount(1);
        expect(Employee::first()->photo_path)->toBe(Applicant::findOrFail($id)->photo_path);
    });

    it('refuses to hire the same person twice', function (): void {
        $id = ($this->apply)()->json('data.id');

        $this->actingAs($this->admin)->postJson("/api/v1/applicants/$id/hire")->assertCreated();
        $this->actingAs($this->admin)->postJson("/api/v1/applicants/$id/hire")->assertStatus(422);

        expect(Employee::count())->toBe(1);
    });
});

describe('editing with a new upload', function (): void {
    it('accepts a multipart edit posted with _method=PATCH', function (): void {
        $id = ($this->register)()->json('data.id');
        $before = Employee::findOrFail($id)->photo_path;

        $response = $this->actingAs($this->admin)->post("/api/v1/employees/$id", [
            '_method' => 'PATCH',
            'position' => 'Senior Driver',
            'photo' => UploadedFile::fake()->create('new.jpg', 120, 'image/jpeg'),
        ])->assertOk();

        expect($response->json('data.position'))->toBe('Senior Driver');
        expect($response->json('data.photo_url'))->not->toBeNull();
        expect(Employee::findOrFail($id)->photo_path)->not->toBe($before);
    });

    it('replaces the old photograph rather than leaving it orphaned on disk', function (): void {
        $id = $this->actingAs($this->admin)->post('/api/v1/employees', [
            ...$this->form,
            'photo' => UploadedFile::fake()->create('first.jpg', 120, 'image/jpeg'),
        ])->json('data.id');

        $this->actingAs($this->admin)->post("/api/v1/employees/$id", [
            '_method' => 'PATCH',
            'photo' => UploadedFile::fake()->create('second.jpg', 120, 'image/jpeg'),
        ])->assertOk();

        expect(Storage::disk('public')->allFiles('people/employees'))->toHaveCount(1);
    });

    it('accepts a multipart edit of an applicant the same way', function (): void {
        $id = ($this->apply)()->json('data.id');

        $response = $this->actingAs($this->admin)->post("/api/v1/applicants/$id", [
            '_method' => 'PATCH',
            'rating' => 4,
            'resume' => UploadedFile::fake()->create('cv.pdf', 120, 'application/pdf'),
        ])->assertOk();

        expect($response->json('data.rating'))->toBe(4);
        expect($response->json('data.resume_url'))->not->toBeNull();
    });
});
