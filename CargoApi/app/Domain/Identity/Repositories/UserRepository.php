<?php

declare(strict_types=1);

namespace App\Domain\Identity\Repositories;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\DriverContact;
use App\Domain\Shared\Enums\CrewRole;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Repositories\Repository;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class UserRepository extends Repository
{
    protected function model(): string
    {
        return User::class;
    }

    public function query(): Builder
    {
        return User::query()->with('driver:id,company_id,user_id,role,licence_no,licence_expiry,status')->orderBy('name');
    }

    protected function searchable(): array
    {
        return ['name', 'email'];
    }

    public function findByEmail(string $email): ?User
    {
        return $this->query()->where('email', $email)->first();
    }

    public function emailTaken(string $email): bool
    {
        return app(Tenant::class)->across(fn () => User::query()->where('email', $email)->exists());
    }

    public function contactAvailable(string $contact, ?User $except = null): bool
    {
        return app(Tenant::class)->across(fn () => ! $this->contactQuery($contact)
            ->when($except, fn ($query) => $query->whereKeyNot($except->id))->exists());
    }

    public function contactInOtherCompany(string $contact, string $companyId): bool
    {
        return app(Tenant::class)->across(fn () => $this->contactQuery($contact)
            ->where('users.company_id', '<>', $companyId)->exists());
    }

    private function contactQuery(string $contact): Builder
    {
        $variants = DriverContact::storedVariants($contact);

        return $this->query()
            ->with(['employee.jobPosition', 'truckerDriver'])
            ->where(function (Builder $query) use ($variants): void {
                $query->where(function (Builder $query) use ($variants): void {
                    $query->portalAccounts()->whereHas('employee', fn (Builder $employee) => $this->whereContact($employee, 'contact', $variants)->onStaff());
                })->orWhere(function (Builder $query) use ($variants): void {
                    $query->where('role', Role::Driver->value)->whereDoesntHave('employee', fn ($e) => $e->withTrashed())
                        ->where('email', 'not like', '%'.User::INTERNAL_DRIVER_EMAIL_SUFFIX)
                        ->whereHas('driver', fn (Builder $driver) => $this->whereContact($driver, 'contact', $variants));
                })->orWhere(function (Builder $query) use ($variants): void {
                    $query->where('role', Role::TruckerDriver->value)
                        ->where('email', 'not like', '%'.User::INTERNAL_DRIVER_EMAIL_SUFFIX)
                        ->whereHas('truckerDriver', fn (Builder $driver) => $this->whereContact($driver, 'phone', $variants));
                });
            });
    }

    public function findByContact(string $contact): ?User
    {
        // Employee numbers are only unique within a company.
        $query = DriverContact::isEmployeeNumber($contact)
            ? $this->query()->with('employee.jobPosition')
                ->whereIn('role', CrewRole::values())
                ->where('email', 'like', '%'.User::INTERNAL_DRIVER_EMAIL_SUFFIX)
                ->whereHas('company', fn (Builder $company) => $company->active()->where('code', DriverContact::CREW_COMPANY))
                ->whereHas('employee', fn (Builder $employee) => $employee->onStaff()
                    ->whereColumn('employees.company_id', 'users.company_id')
                    ->where('employee_no', strtoupper(trim($contact))))
            : $this->contactQuery($contact);
        $users = $query->limit(2)->get();

        // Never choose between accounts sharing a number, including across companies.
        if ($users->count() !== 1) {
            return null;
        }
        $user = $users->first();
        if ($user->usesInternalDriverLogin() && in_array($user->role, CrewRole::values(), true)
            && ($user->employee?->contactLoginRole()?->value !== $user->role
                || ($user->driver && $user->driver->role->value !== $user->role))) {
            return null;
        }

        return $user;
    }

    /** @param list<string> $variants */
    private function whereContact(Builder $driver, string $column, array $variants): Builder
    {
        $table = $driver->getModel()->getTable();
        $digits = $driver->getQuery()->getGrammar()->wrap("$table.$column");
        foreach (['+', ' ', '-', '(', ')', '.'] as $separator) {
            $digits = "replace($digits, '$separator', '')";
        }

        return $driver->whereColumn("$table.company_id", 'users.company_id')
            ->whereIn(DB::raw($digits), $variants);
    }
}
