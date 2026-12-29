<?php

declare(strict_types=1);

namespace App\Domain\Hr\Models;

use App\Domain\Driver\Models\Driver;
use App\Domain\Identity\Models\Position;
use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\DriverContact;
use App\Domain\Payroll\Models\StoreCredit;
use App\Domain\Shared\Enums\CrewRole;
use App\Domain\Shared\Enums\EmploymentType;
use App\Domain\Shared\Enums\PayBasis;
use App\Domain\Shared\Enums\PayrollScope;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

class Employee extends Model
{
    use BelongsToCompany, HasUlids, SoftDeletes;

    private array $loadedJobIds = [];

    private ?Collection $loadedJobs = null;

    protected $fillable = [
        'employee_no', 'first_name', 'last_name', 'middle_name',
        'position', 'position_id', 'additional_position_ids', 'department', 'employment_type', 'status',
        'hired_on', 'birth_date', 'contact', 'blood_type', 'religion', 'email', 'address',
        'emergency_contact', 'emergency_phone',
        'sss_enrolled', 'philhealth_enrolled', 'pagibig_enrolled', 'withholding_tax_enabled',
        'photo_path', 'driver_id', 'user_id', 'notes',
    ];

    protected function casts(): array
    {
        return [
            'additional_position_ids' => 'array',
            'hired_on' => 'date',
            'birth_date' => 'date',
            'employment_type' => EmploymentType::class,
            'sss_enrolled' => 'boolean',
            'withholding_tax_enabled' => 'boolean',
            'philhealth_enrolled' => 'boolean',
            'pagibig_enrolled' => 'boolean',
            'status' => StatusValue::class,
            'virtual_appearance' => 'array',
        ];
    }

    /** @return array{sss: bool, philhealth: bool, pagibig: bool} */
    public function statutoryEnrolment(): array
    {
        return [
            'sss' => $this->sss_enrolled ?? false,
            'philhealth' => $this->philhealth_enrolled ?? false,
            'pagibig' => $this->pagibig_enrolled ?? false,
        ];
    }

    public function hasStatutoryExemption(): bool
    {
        return in_array(false, $this->statutoryEnrolment(), true);
    }

    public function storeCredits(): HasMany
    {
        return $this->hasMany(StoreCredit::class);
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class)
            ->orderByDesc('effective_from')
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    public function contractOn(Carbon|string|null $date = null, ?PayrollScope $scope = null): ?Contract
    {
        $scope ??= $this->primaryPayrollScope();
        $legacyScope = $this->driver_id === null ? PayrollScope::Office : PayrollScope::Crew;
        $relation = $this->relationLoaded('contracts') ? $this->contracts : null;

        if ($relation !== null) {
            $on = Carbon::parse($date)->endOfDay();

            return $relation->first(
                static fn (Contract $contract): bool => $contract->effective_from !== null
                    && $contract->effective_from->lessThanOrEqualTo($on)
                    && ($contract->payroll_scope ?? $legacyScope) === $scope,
            );
        }

        return $this->contractsForPayroll($scope)->inForceOn($date)->first();
    }

    public function contractsForPayroll(PayrollScope $scope): HasMany
    {
        $legacyScope = $this->driver_id === null ? PayrollScope::Office : PayrollScope::Crew;

        return $this->contracts()->where(fn ($contracts) => $contracts->where('payroll_scope', $scope->value)
            ->when($legacyScope === $scope, fn ($legacy) => $legacy->orWhereNull('payroll_scope')));
    }

    public function payBasisOn(Carbon|string|null $date = null, ?PayrollScope $scope = null): PayBasis
    {
        return $this->contractOn($date, $scope)?->pay_basis ?? PayBasis::Monthly;
    }

    public function amountCentsOn(Carbon|string|null $date = null): int
    {
        return (int) ($this->contractOn($date)?->amount_cents ?? 0);
    }

    public function paidPerUnitWorked(): bool
    {
        return $this->payBasisOn()->countsWork();
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(Driver::class);
    }

    public function jobPosition(): BelongsTo
    {
        return $this->belongsTo(Position::class, 'position_id');
    }

    /** @return Collection<int, Position> */
    public function additionalJobs(): Collection
    {
        $ids = $this->additional_position_ids ?? [];
        if ($this->loadedJobs === null || $this->loadedJobIds !== $ids) {
            $this->loadedJobIds = $ids;
            $this->loadedJobs = $ids === [] ? new Collection : Position::query()->whereKey($ids)->get();
        }

        return $this->loadedJobs;
    }

    public function primaryPayrollScope(): PayrollScope
    {
        if ($this->jobPosition?->crewRole() !== null || CrewRole::tryFrom(strtolower(trim((string) $this->position))) !== null) {
            return PayrollScope::Crew;
        }

        return $this->driver_id === null || $this->additionalJobs()->contains(fn (Position $job) => $job->crewRole() !== null)
            ? PayrollScope::Office : PayrollScope::Crew;
    }

    public function payrollPosition(PayrollScope $scope): ?Position
    {
        if ($this->primaryPayrollScope() === $scope) {
            return $this->jobPosition;
        }

        return $this->additionalJobs()->first(fn (Position $job) => ($job->crewRole() !== null) === ($scope === PayrollScope::Crew));
    }

    public function isOfficePayrollStaff(): bool
    {
        return $this->primaryPayrollScope() === PayrollScope::Office || $this->payrollPosition(PayrollScope::Office) !== null;
    }

    public function assignedCrewRole(): ?CrewRole
    {
        $roles = $this->additionalJobs()->toBase()->map(fn (Position $job) => $job->crewRole());
        $roles->push($this->jobPosition?->crewRole());

        return $roles->contains(CrewRole::Driver) ? CrewRole::Driver : $roles->first(fn ($role) => $role !== null);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function applicant(): HasOne
    {
        return $this->hasOne(Applicant::class);
    }

    public function fullName(): string
    {
        return trim("{$this->first_name} {$this->last_name}");
    }

    public function isActive(): bool
    {
        return $this->status === StatusValue::Active;
    }

    public function canUseEmployeeNumber(): bool
    {
        return DriverContact::isEmployeeNumber($this->employee_no) && $this->contactLoginRole() !== null
            && $this->company?->code === DriverContact::CREW_COMPANY;
    }

    public function contactLoginRole(): ?CrewRole
    {
        if (! $this->isActive()) {
            return null;
        }

        return $this->jobPosition !== null
            ? $this->jobPosition->crewRole()
            : CrewRole::tryFrom(strtolower(trim((string) $this->position)));
    }

    public function scopeOnStaff(Builder $query): Builder
    {
        return $query->where('status', StatusValue::Active->value);
    }
}
