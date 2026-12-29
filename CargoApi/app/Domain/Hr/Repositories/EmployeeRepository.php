<?php

declare(strict_types=1);

namespace App\Domain\Hr\Repositories;

use App\Domain\Hr\Models\Employee;
use App\Domain\Shared\Repositories\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class EmployeeRepository extends Repository
{
    protected function model(): string
    {
        return Employee::class;
    }

    public function query(): Builder
    {
        return Employee::query()
            ->with(['company:id,code', 'driver:id,name,status', 'user:id,name,email,role,must_change_password,temporary_password_expires_at,developer_access', 'jobPosition:id,key,name,drives', 'contracts'])
            ->orderBy('last_name')
            ->orderBy('first_name');
    }

    protected function searchable(): array
    {
        return ['first_name', 'last_name', 'employee_no', 'position', 'contact', 'email'];
    }

    protected function applyFilters(Builder $query, array $filters): Builder
    {
        $query = parent::applyFilters($query, $filters);

        if (! empty($filters['position'])) {
            $query->where('position', 'like', '%'.$filters['position'].'%');
        }

        if (! empty($filters['department'])) {
            $query->where('department', $filters['department']);
        }

        if (! empty($filters['employment_type'])) {
            $query->whereIn('employment_type', (array) $filters['employment_type']);
        }

        if (array_key_exists('has_account', $filters) && $filters['has_account'] !== null) {
            $filters['has_account']
                ? $query->whereNotNull('user_id')
                : $query->whereNull('user_id');
        }

        return $query;
    }

    public function nextEmployeeNo(): string
    {
        $count = Employee::withTrashed()->count() + 1;

        do {
            $candidate = 'EMP-'.str_pad((string) $count, 4, '0', STR_PAD_LEFT);
            $count++;
        } while (Employee::withTrashed()->where('employee_no', $candidate)->exists());

        return $candidate;
    }

    /** @return array<string, int> */
    public function countsByPosition(): array
    {
        return Employee::query()
            ->onStaff()
            ->selectRaw('position, count(*) as aggregate')
            ->groupBy('position')
            ->pluck('aggregate', 'position')
            ->map(static fn ($n): int => (int) $n)
            ->all();
    }

    /** @return array<string, int> */
    public function headcountByStatus(): array
    {
        $names = Employee::query()
            ->get(['id', 'first_name', 'middle_name', 'last_name', 'birth_date', 'status'])
            ->groupBy(static function (Employee $employee): string {
                $name = trim("{$employee->first_name} {$employee->middle_name} {$employee->last_name}");
                $normalized = Str::ascii($name);
                $normalized = trim(preg_replace('/[^a-z0-9]+/i', ' ', $normalized) ?? '');

                return $normalized === '' ? 'employee:'.$employee->id : strtolower($normalized);
            });

        $counts = [];
        foreach ($names as $matches) {
            $birthDates = $matches->map(static fn (Employee $employee): ?string => $employee->birth_date?->toDateString())
                ->filter()->unique()->count();
            // A record without a birth date cannot be assigned to either person when the dates disagree.
            $people = $matches->groupBy(static fn (Employee $employee): string => $birthDates < 2
                ? 'same'
                : ($employee->birth_date?->toDateString() ?? 'employee:'.$employee->id));

            foreach ($people as $records) {
                $status = $records->contains(static fn (Employee $employee): bool => $employee->isActive())
                    ? 'active'
                    : 'inactive';
                $counts[$status] = ($counts[$status] ?? 0) + 1;
            }
        }

        return $counts;
    }
}
