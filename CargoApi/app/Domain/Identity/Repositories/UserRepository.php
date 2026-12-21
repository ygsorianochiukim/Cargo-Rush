<?php

declare(strict_types=1);

namespace App\Domain\Identity\Repositories;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\DriverContact;
use App\Domain\Shared\Enums\CrewRole;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Repositories\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class UserRepository extends Repository
{
    protected function model(): string
    {
        return User::class;
    }

    public function query(): Builder
    {
        return User::query()->with('driver:id,user_id,role,licence_no,licence_expiry,status')->orderBy('name');
    }

    protected function searchable(): array
    {
        return ['name', 'email'];
    }

    public function findByEmail(string $email): ?User
    {
        return $this->query()->where('email', $email)->first();
    }

    public function findDriverByContactAndName(string $contact, string $name): ?User
    {
        $variants = DriverContact::storedVariants($contact);
        $name = Str::lower(Str::squish($name));

        $users = $this->query()
            ->with(['driver:id,user_id,name,role,licence_no,licence_expiry,status', 'truckerDriver', 'employee.jobPosition'])
            ->where(function (Builder $query) use ($variants): void {
                $query->where(function (Builder $query) use ($variants): void {
                    $query->where('role', Role::Driver->value)
                        ->where('email', 'not like', '%'.User::INTERNAL_DRIVER_EMAIL_SUFFIX)
                        ->whereHas('driver', fn (Builder $driver) => $this->whereContact($driver, 'contact', $variants));
                })->orWhere(function (Builder $query) use ($variants): void {
                    $query->whereIn('role', CrewRole::values())
                        ->where('email', 'like', '%'.User::INTERNAL_DRIVER_EMAIL_SUFFIX)
                        ->whereHas('employee', fn (Builder $employee) => $this->whereContact($employee, 'contact', $variants));
                })->orWhere(function (Builder $query) use ($variants): void {
                    $query->where('role', Role::TruckerDriver->value)
                        ->where('email', 'not like', '%'.User::INTERNAL_DRIVER_EMAIL_SUFFIX)
                        ->whereHas('truckerDriver', fn (Builder $driver) => $this->whereContact($driver, 'phone', $variants));
                });
            })
            ->reorder()
            ->lazyById();

        $match = null;
        foreach ($users as $user) {
            $recordName = match (true) {
                $user->usesInternalDriverLogin() => $user->employee?->contactLoginRole()?->value === $user->role
                    && ($user->driver === null || $user->driver->role->value === $user->role)
                        ? $user->employee->fullName() : null,
                $user->role === Role::Driver->value => $user->driver?->name,
                default => $user->truckerDriver?->name,
            };
            if ($recordName === null || Str::lower(Str::squish($recordName)) !== $name) {
                continue;
            }

            if ($match !== null) {
                return null;
            }

            $match = $user;
        }

        return $match;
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
