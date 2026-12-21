<?php

declare(strict_types=1);

use App\Domain\Driver\Models\Driver;
use App\Domain\Hr\Models\Applicant;
use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\Position;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\Role;
use App\Domain\Tenancy\Models\Company;
use Database\Seeders\NavigationSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\PositionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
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

it('enables helper contact sign-in for personal payroll without driver permissions', function (): void {
    config(['cargo.internal_driver_sign_in' => true]);
    $id = ($this->register)(['position_id' => $this->helperJob->id])
        ->assertCreated()->assertJsonPath('data.can_enable_driver_login', true)->json('data.id');
    $credentials = ['contact' => '+63 917 555 0101', 'name' => 'marco reyes', 'device_name' => 'pixel-9'];
    $this->postJson('/api/v1/driver-login', $credentials)->assertUnprocessable();
    $grant = $this->actingAs($this->admin)->postJson("/api/v1/employees/{$id}/driver-login")
        ->assertCreated()->assertJsonPath('data.role', 'helper');
    $employee = Employee::findOrFail($id);
    expect($employee->driver->isHelper())->toBeTrue()
        ->and($employee->driver->user_id)->toBe($grant->json('data.user_id'));

    $this->postJson('/api/v1/driver-login', $credentials)->assertCreated()
        ->assertJsonPath('data.id', $employee->user_id)
        ->assertJsonPath('data.role', 'helper')
        ->assertJsonPath('data.permissions', [])
        ->assertJsonPath('data.can_access_payroll', true)
        ->assertJsonPath('data.has_fleet_trips', false)
        ->assertJsonPath('data.can_manage_delivery_stores', false);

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
        expect($response->json('meta.credentials.password'))->toBe('cargorush123');
    });

    it('lets the new account sign in', function (): void {
        ($this->giveAccount)();

        $this->postJson('/api/v1/login', [
            'email' => 'marco@cargorush.ph',
            'password' => 'cargorush123',
            'device_name' => 'pixel-8',
        ])->assertCreated();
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
            ->assertJsonMissingPath('meta.credentials');

        $this->postJson('/api/v1/driver-login', $credentials)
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

        $this->actingAs($this->admin)->postJson("/api/v1/employees/{$this->employee->id}/account", [
            'email' => 'ana@cargorush.ph',
            'role' => Role::Dispatcher->value,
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
