<?php

declare(strict_types=1);

namespace App\Domain\Hr\Services;

use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\NavItem;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Repositories\UserRepository;
use App\Domain\Identity\Support\DriverContact;
use App\Domain\Shared\Enums\CrewRole;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Enums\StatusValue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StaffAccountService
{
    public function __construct(private readonly UserRepository $users) {}

    public function createFor(Employee $employee, string $email, string $role): array
    {
        $initial = str_ends_with($email, User::INTERNAL_DRIVER_EMAIL_SUFFIX)
            ? $this->localCrewPassword($employee) : null;
        $password = $initial ?? Str::random(18);
        $user = $this->linkAccount($employee, $email, $role, $password);

        return $this->credentials($employee, $user, $password);
    }

    private function hasLoginIdentifier(Employee $employee, ?User $user = null): bool
    {
        $hasContact = DriverContact::isValid($employee->contact);
        if ($employee->canUseEmployeeNumber() && (! $user || in_array($user->role, CrewRole::values(), true))) {
            // A second company claiming a number would disable the first company's phone login.
            return $user !== null || ! $hasContact || ! $this->users->contactInOtherCompany($employee->contact, $employee->company_id);
        }

        return $hasContact && $this->users->contactAvailable($employee->contact, $user);
    }

    private function localCrewPassword(Employee $employee): ?string
    {
        $password = config('cargo.hr.local_crew_initial_password');
        if (! app()->environment('local') || ! is_string($password) || trim($password) === ''
            || ! $employee->contactLoginRole() || $employee->company?->code !== DriverContact::CREW_COMPANY) {
            return null;
        }

        return $password;
    }

    public function canInitializeCrewPassword(Employee $employee): bool
    {
        $role = $employee->contactLoginRole();
        $user = $employee->user;
        if (! config('cargo.internal_driver_sign_in') || ! $role || ! $user
            || $employee->company?->code !== DriverContact::CREW_COMPANY || ! $employee->company->isActive()
            || $user->company_id !== $employee->company_id || ! $user->usesInternalDriverLogin()
            || ! $user->must_change_password || $user->temporary_password_expires_at !== null
            || $user->role !== $role->value || $user->developer_access || ! $this->hasLoginIdentifier($employee, $user)) {
            return false;
        }

        $driver = $employee->driver;

        return ! $driver || ($driver->user_id === $user->id && $driver->role === $role && $driver->status !== StatusValue::Inactive);
    }

    // Only the interactive crew setup command supplies a password outside local development.
    public function initializeCrewPassword(Employee $employee, #[\SensitiveParameter] ?string $temporaryPassword = null): bool
    {
        return DB::transaction(function () use ($employee, $temporaryPassword): bool {
            $current = Employee::query()->lockForUpdate()->findOrFail($employee->id);
            $current->setRelation('user', $current->user()->lockForUpdate()->first());
            $current->setRelation('driver', $current->driver()->lockForUpdate()->first());
            $password = $temporaryPassword ?? $this->localCrewPassword($current);
            if (! $password || $current->contact !== $employee->contact || $current->employee_no !== $employee->employee_no
                || $current->user_id !== $employee->user_id || ! $this->canInitializeCrewPassword($current)) {
                return false;
            }

            $current->user->forceFill([
                'password' => $password,
                'temporary_password_expires_at' => $temporaryPassword === null ? now()->addDay() : now()->addHour(),
            ])->saveOrFail();

            return true;
        });
    }

    // The preview and the locked write use the same roster and fleet checks.
    public function canPrepareCrewLogin(Employee $employee, bool $lockFleet = false): bool
    {
        $role = $employee->contactLoginRole();
        if (! $role || $employee->user_id || ($employee->email && $this->users->emailTaken($employee->email))
            || ! $this->hasLoginIdentifier($employee)) {
            return false;
        }

        if (! $employee->driver_id) {
            return true;
        }

        $fleet = $employee->driver()->withTrashed();
        if ($lockFleet) {
            $fleet->lockForUpdate();
        }
        $driver = $fleet->first();

        return $driver && ! $driver->user_id && $driver->role === $role
            && ($driver->trashed() || $driver->status !== StatusValue::Inactive)
            && (! DriverContact::isValid($employee->contact) || ! DriverContact::isValid($driver->contact)
                || DriverContact::digits($driver->contact) === DriverContact::digits($employee->contact));
    }

    public function prepareCrewLogin(Employee $employee, bool $allowLocalPassword = false): bool
    {
        return DB::transaction(function () use ($employee, $allowLocalPassword): bool {
            $current = Employee::query()->lockForUpdate()->findOrFail($employee->id);
            if (! config('cargo.internal_driver_sign_in') || $current->contact !== $employee->contact
                || $current->employee_no !== $employee->employee_no || $current->contactLoginRole() !== $employee->contactLoginRole()
                || ! $this->canPrepareCrewLogin($current, lockFleet: true)) {
                return false;
            }

            $this->linkAccount(
                $current,
                Str::uuid()->toString().User::INTERNAL_DRIVER_EMAIL_SUFFIX,
                $current->contactLoginRole()->value,
                $allowLocalPassword ? $this->localCrewPassword($current) : null,
            );

            return true;
        });
    }

    private function linkAccount(Employee $employee, string $email, string $role, ?string $password): User
    {
        abort_if(
            $employee->user_id !== null,
            422,
            'This employee already has an account.',
        );

        abort_if(
            $this->users->emailTaken($email),
            422,
            'That address already belongs to another account.',
        );

        return DB::transaction(function () use ($employee, $email, $role, $password): User {
            $employee = Employee::query()->lockForUpdate()->findOrFail($employee->id);
            abort_if($employee->user_id !== null, 422, 'This employee already has an account.');

            $user = User::create([
                'name' => $employee->fullName(),
                'phone' => str_ends_with($email, User::INTERNAL_DRIVER_EMAIL_SUFFIX) && filled($employee->contact)
                    ? $employee->contact : null,
                'email' => $email,
                'password' => $password ?? Str::random(64),
                'role' => $role,
            ]);

            $user->forceFill([
                'must_change_password' => true,
                'temporary_password_expires_at' => $password === null ? null : now()->addDay(),
            ])->save();
            $employee->forceFill(['user_id' => $user->id])->save();

            if ($employee->driver !== null && $employee->driver->user_id === null) {
                $employee->driver->forceFill(['user_id' => $user->id])->save();
            }

            return $user;
        });
    }

    public function linkOwnAdministratorLogin(User $user): void
    {
        abort_unless($user->systemRole() === Role::Administrator && $user->company_id !== null, 403);

        if ($user->employee()->where('company_id', $user->company_id)->exists()) {
            return;
        }

        $matches = Employee::query()
            ->where('company_id', $user->company_id)
            ->whereRaw('LOWER(TRIM(email)) = ?', [mb_strtolower(trim($user->email))])
            ->limit(2)->get();

        abort_if($matches->isEmpty(), 422,
            'In the web console, go to People → Employees. Register your record if needed, save your administrator sign-in email on it, then try again.');
        abort_unless($matches->count() === 1, 422,
            'More than one employee record uses this email. Open your own record in People → Employees and link it there.');

        $this->linkAdministrator($matches->first(), $user);
    }

    public function linkAdministrator(Employee $employee, User $user): Employee
    {
        abort_unless($user->systemRole() === Role::Administrator && $user->company_id !== null
            && $user->company_id === $employee->company_id, 403);

        return DB::transaction(function () use ($employee, $user): Employee {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $employee = Employee::query()->lockForUpdate()->findOrFail($employee->id);
            abort_unless($user->systemRole() === Role::Administrator && $user->company_id === $employee->company_id, 403);

            if ($employee->user_id === $user->id) {
                return $employee;
            }

            abort_if($employee->user_id !== null, 422, 'This employee already has an account.');
            abort_unless($employee->email && strcasecmp(trim($employee->email), $user->email) === 0, 422,
                'The employee email must match your administrator sign-in email.');
            abort_if(Employee::withTrashed()->where('user_id', $user->id)->exists(), 422,
                'Your login is already linked to an employee record.');

            $driver = $employee->driver()->lockForUpdate()->first();
            abort_if($driver?->user_id !== null && $driver->user_id !== $user->id, 422,
                'This employee’s driver record already belongs to another account.');

            $employee->update(['user_id' => $user->id]);

            return $employee;
        });
    }

    public function provision(Employee $employee): ?array
    {
        if (! config('cargo.internal_driver_sign_in') || ! $employee->isActive() || $employee->user_id
            || $employee->driver?->user_id
            || ($employee->email && $this->users->emailTaken($employee->email))
            || ! $this->hasLoginIdentifier($employee)) {
            return null;
        }

        // Keep back-office email access available when HR supplied an unused email.
        if ($employee->email && ! $employee->driver_id && ! $employee->contactLoginRole()) {
            return $this->createFor($employee, $employee->email, 'employee');
        }

        return $this->enableDriverLogin($employee);
    }

    public function enableDriverLogin(Employee $employee): array
    {
        abort_unless(config('cargo.internal_driver_sign_in') === true, 403, 'Contact sign-in is unavailable.');

        return DB::transaction(function () use ($employee): array {
            $employee = Employee::query()->lockForUpdate()->findOrFail($employee->id);
            abort_unless($employee->isActive(), 422, 'An active employee is required.');
            abort_if($employee->user_id !== null, 422, 'This employee already has an account.');
            abort_unless($this->hasLoginIdentifier($employee), 422, 'A unique contact number or eligible employee number is required.');
            $role = $employee->contactLoginRole();
            $driver = $employee->driver()->lockForUpdate()->first();
            abort_if($driver && ($driver->role !== $role || $driver->user_id !== null), 422, 'Check the fleet role and existing login first.');

            return $this->createFor($employee, Str::uuid()->toString().User::INTERNAL_DRIVER_EMAIL_SUFFIX, $role?->value ?? 'employee');
        });
    }

    public function resetTemporaryPassword(Employee $employee, User $actor): array
    {
        return DB::transaction(function () use ($employee, $actor): array {
            $employee = Employee::query()->lockForUpdate()->findOrFail($employee->id);
            abort_unless($employee->isActive() && $employee->user_id !== null, 422, 'An active employee login is required.');
            $user = $employee->user()->portalAccounts()->lockForUpdate()->firstOrFail();
            abort_unless($user->canReceiveStaffPasswordFrom($actor), 403);
            if ($user->usesInternalDriverLogin()) {
                abort_unless(config('cargo.internal_driver_sign_in') && $this->hasLoginIdentifier($employee, $user),
                    422, 'A unique contact number or eligible employee number is required.');
            }
            $password = Str::random(18);
            $user->forceFill(['password' => $password, 'remember_token' => Str::random(60),
                'must_change_password' => true, 'temporary_password_expires_at' => now()->addDay()])->saveOrFail();
            $this->revokeSessions($user);

            return $this->credentials($employee, $user, $password);
        });
    }

    public function revokeSessions(User $user): void
    {
        $user->tokens()->delete();
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table'))->where('user_id', $user->id)->delete();
        }
    }

    private function credentials(Employee $employee, User $user, string $password): array
    {
        return [
            'email' => $user->usesInternalDriverLogin() ? null : $user->email,
            'contact' => $employee->contact,
            'password' => $password,
            'expires_at' => $user->temporary_password_expires_at->toIso8601String(),
        ];
    }

    public function assignRole(User $user, string $role): User
    {
        if ($user->role === $role) {
            return $user;
        }

        return DB::transaction(function () use ($user, $role): User {
            $user->forceFill(['role' => $role])->save();

            DB::table('user_modules')->where('user_id', $user->id)->delete();

            return $user->refresh();
        });
    }

    /**
     * @param  string[]  $navKeys
     * @return array{assigned: string[], rejected: string[]}
     */
    public function assignModules(User $user, array $navKeys): array
    {
        $permitted = $this->permittedKeys($user);

        $requested = array_values(array_unique(array_filter($navKeys)));
        $assigned = array_values(array_intersect($requested, $permitted));
        $rejected = array_values(array_diff($requested, $permitted));

        DB::transaction(function () use ($user, $assigned): void {
            DB::table('user_modules')->where('user_id', $user->id)->delete();

            if ($assigned === []) {
                return;
            }

            DB::table('user_modules')->insert(array_map(
                static fn (string $key): array => [
                    'user_id' => $user->id,
                    'nav_key' => $key,
                    'created_at' => now(),
                    'updated_at' => now(),
                ],
                $assigned,
            ));
        });

        return ['assigned' => $assigned, 'rejected' => $rejected];
    }

    /** @return array<string, mixed> */
    public function moduleState(User $user): array
    {
        $permitted = $this->permittedKeys($user);
        $assigned = $this->assignedKeys($user);

        return [
            'role' => $user->role,
            'role_label' => $user->roleLabel(),
            'available' => NavItem::query()
                ->whereIn('key', $permitted)
                ->orderBy('order')
                ->get(['key', 'label', 'group', 'icon'])
                ->all(),
            'assigned' => $assigned,
            'customised' => $assigned !== [],
        ];
    }

    /** @return string[] */
    private function permittedKeys(User $user): array
    {
        $permissions = $user->permissions();

        return NavItem::query()
            ->where('web', true)
            ->get()
            ->filter(fn (NavItem $item): bool => match ($item->permission) {
                Permission::VIRTUAL_OPERATIONS_ACCESS => $user->canAccessVirtualOperations(),
                default => $item->permission === null || in_array('*', $permissions, true)
                    || in_array($item->permission, $permissions, true),
            })
            ->pluck('key')
            ->all();
    }

    /** @return string[] */
    private function assignedKeys(User $user): array
    {
        return DB::table('user_modules')
            ->where('user_id', $user->id)
            ->pluck('nav_key')
            ->all();
    }
}
