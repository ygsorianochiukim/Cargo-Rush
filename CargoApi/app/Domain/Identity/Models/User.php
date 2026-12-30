<?php

declare(strict_types=1);

namespace App\Domain\Identity\Models;

use App\Domain\Customer\Models\Customer;
use App\Domain\Dashboard\Models\ShareholderDocument;
use App\Domain\Driver\Models\Driver;
use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\Role as RoleRecord;
use App\Domain\Identity\Notifications\ResetPasswordLink;
use App\Domain\Shared\Enums\CrewRole;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use App\Domain\Trucker\Models\Trucker;
use App\Domain\Trucker\Models\TruckerDriver;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    public const INTERNAL_DRIVER_EMAIL_SUFFIX = '@drivers.invalid';

    public const INTERNAL_OWNER_EMAIL_SUFFIX = '@owners.invalid';

    private const EXTERNAL_ROLES = [Role::Customer, Role::Trucker, Role::TruckerDriver];

    private const OIC_TITLES = ['oic', 'officer-in-charge', 'officer-in-charge-oic'];

    /** @use HasFactory<UserFactory> */
    use BelongsToCompany, HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name', 'email', 'phone', 'password', 'role', 'customer_id', 'chooses_carrier', 'avatar_url',
    ];

    protected $hidden = ['password', 'remember_token', 'discord_budget_user_id'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'must_change_password' => 'boolean',
            'temporary_password_expires_at' => 'datetime',
            'chooses_carrier' => 'boolean',
            'developer_access' => 'boolean',
            'portal_access' => 'array',
        ];
    }

    protected function setRoleAttribute(mixed $value): void
    {
        $this->attributes['role'] = $value instanceof \BackedEnum
            ? $value->value
            : (string) $value;
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetPasswordLink($token));
    }

    public function roleRecord(): BelongsTo
    {
        return $this->belongsTo(RoleRecord::class, 'role', 'key');
    }

    public function systemRole(): ?Role
    {
        return Role::tryFrom((string) $this->role);
    }

    public function roleLabel(): string
    {
        return $this->roleRecord?->name
            ?? $this->systemRole()?->label()
            ?? Str::headline((string) $this->role);
    }

    public function driver(): HasOne
    {
        return $this->hasOne(Driver::class);
    }

    public function hasFleetTrips(): bool
    {
        return $this->systemRole() === Role::Driver
            && $this->driver !== null
            && ! $this->driver->isHelper();
    }

    public function canManageDeliveryStoresOnMobile(): bool
    {
        return $this->company_id !== null
            && ! in_array($this->systemRole(), self::EXTERNAL_ROLES, true)
            && ($this->hasPermission('trips.manage') || ($this->hasFleetTrips() && $this->hasPermission('trips.view')));
    }

    public function canViewHelperTrips(): bool
    {
        return $this->isActiveHelper()
            && $this->driver?->isHelper()
            && $this->driver->company_id === $this->company_id
            && $this->driver->status !== StatusValue::Inactive
            && ($this->role === Role::Driver->value || $this->employee->driver_id === $this->driver->id);
    }

    public function canCaptureDeliveryBranches(): bool
    {
        return $this->isActiveHelper();
    }

    private function isActiveHelper(): bool
    {
        return $this->company_id !== null && match ($this->role) {
            CrewRole::Helper->value => $this->employee?->contactLoginRole() === CrewRole::Helper,
            Role::Driver->value => $this->driver?->isHelper() && $this->driver->status === StatusValue::Active,
            default => false,
        };
    }

    public function employee(): HasOne
    {
        return $this->hasOne(Employee::class);
    }

    public function usesInternalDriverLogin(): bool
    {
        return str_ends_with($this->email, self::INTERNAL_DRIVER_EMAIL_SUFFIX);
    }

    public function canReceiveStaffPasswordFrom(self $actor): bool
    {
        if ($this->is($actor) || $this->developer_access || $this->systemRole() === Role::Administrator
            || in_array($this->systemRole(), self::EXTERNAL_ROLES, true)) {
            return false;
        }

        return $actor->systemRole() === Role::Administrator
            || $this->role === 'employee'
            || ($this->usesInternalDriverLogin() && in_array($this->role, ['driver', 'helper'], true));
    }

    public function trucker(): HasOne
    {
        return $this->hasOne(Trucker::class);
    }

    public function truckerDriver(): HasOne
    {
        return $this->hasOne(TruckerDriver::class);
    }

    public function choosesCarrier(): bool
    {
        return (bool) $this->chooses_carrier;
    }

    public function awaitingCarrier(): bool
    {
        return $this->company_id === null
            && $this->choosesCarrier()
            && $this->role === Role::Customer->value;
    }

    protected function mayHaveNoCompany(): bool
    {
        return $this->awaitingCarrier();
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /** @return string[] */
    public function permissions(): array
    {
        $record = $this->roleRecord;
        $permissions = $record?->permissionKeys() ?? $this->systemRole()?->permissions() ?? [];

        if ($record !== null && ! $record->isActive()) {
            return array_values(array_diff($permissions, [Permission::DEVELOPER_ACCESS, Permission::BUDGET_APPROVE]));
        }

        if ($this->developer_access && $this->canEditOwnDeveloperAccess()
            && ! in_array(Permission::DEVELOPER_ACCESS, $permissions, true)) {
            $permissions[] = Permission::DEVELOPER_ACCESS;
        }

        if (! in_array(Permission::BUDGET_APPROVE, $permissions, true)
            && (in_array(Permission::DEVELOPER_ACCESS, $permissions, true) || $this->hasOfficerInChargePosition())) {
            $permissions[] = Permission::BUDGET_APPROVE;
        }

        return $permissions;
    }

    public function isOfficerInCharge(): bool
    {
        return in_array($this->role, self::OIC_TITLES, true) || $this->hasOfficerInChargePosition();
    }

    private function hasOfficerInChargePosition(): bool
    {
        if ($this->company_id === null || in_array($this->systemRole(), self::EXTERNAL_ROLES, true)) {
            return false;
        }

        $employee = $this->employee;
        if ($employee === null || $employee->company_id !== $this->company_id || ! $employee->isActive()) {
            return false;
        }

        if ($employee->position_id === null && in_array(Str::slug((string) $employee->position), self::OIC_TITLES, true)) {
            return true;
        }

        $matches = fn (Position $position): bool => $position->company_id === $this->company_id
            && $position->status === StatusValue::Active
            && (in_array($position->key, self::OIC_TITLES, true) || in_array(Str::slug($position->name), self::OIC_TITLES, true));

        return ($employee->jobPosition !== null && $matches($employee->jobPosition)) || $employee->additionalJobs()->contains($matches);
    }

    public function canAccessVirtualOperations(): bool
    {
        return ($this->systemRole() === Role::Administrator && ($this->roleRecord?->isActive() ?? true))
            || $this->hasPermission(Permission::DEVELOPER_ACCESS);
    }

    public function canEditOwnDeveloperAccess(): bool
    {
        if ($this->systemRole() !== Role::Administrator) {
            return false;
        }

        $role = $this->roleRecord;

        return $role === null || ($role->isActive() && Permission::allows($role->permissionKeys(), 'access.manage'));
    }

    public function hasPermission(string $permission): bool
    {
        if ($permission === Permission::VIRTUAL_OPERATIONS_ACCESS) {
            return $this->canAccessVirtualOperations();
        }

        return match ($permission) {
            Permission::FUND_RELEASE => ($this->roleRecord?->isActive() ?? true)
                && Permission::allows($this->permissions(), $permission),
            Permission::SHAREHOLDERS_ACCESS => $this->portalAccess()['shareholders'],
            Permission::COOP_ACCESS => $this->portalAccess()['coop'],
            Permission::MARKETING_ACCESS => $this->portalAccess()['marketing'],
            Permission::CASH_FLOW_ACCOUNT_LINK => $this->portalAccess()['cash_flow_account_link'],
            Permission::SHAREHOLDER_DOCUMENT_UPLOAD => $this->portalAccess()['shareholder_document_upload'],
            default => Permission::allows($this->permissions(), $permission),
        };
    }

    /** @return array{shareholders: bool, marketing: bool, coop: bool, cash_flow_account_link: bool, shareholder_document_upload: bool, shareholder_document_companies: list<string>} */
    public function portalAccess(): array
    {
        $role = $this->roleRecord;
        if (! $this->company_id || in_array($this->systemRole(), self::EXTERNAL_ROLES, true)
            || ($role && ! $role->isActive())) {
            return [
                'shareholders' => false,
                'marketing' => false,
                'coop' => false,
                'cash_flow_account_link' => false,
                'shareholder_document_upload' => false,
                'shareholder_document_companies' => [],
            ];
        }

        $permissions = $role?->permissionKeys() ?? [];
        $overrides = $this->portal_access ?? [];
        $owner = in_array($this->role, ['owner', 'company-owner'], true);
        $shareholders = $overrides['shareholders'] ?? ($owner || Permission::allows($permissions, Permission::SHAREHOLDERS_ACCESS));
        $documentCompanies = array_keys(ShareholderDocument::COMPANIES);
        $visibleCompanies = array_values(array_intersect($documentCompanies, $overrides['shareholder_document_companies'] ?? $documentCompanies));

        return [
            'shareholders' => $shareholders,
            'marketing' => $overrides['marketing'] ?? ($owner || in_array($this->role, ['ceo', 'chief-executive-officer', 'general-manager'], true)),
            'coop' => $overrides['coop'] ?? Permission::allows($permissions, Permission::COOP_ACCESS),
            'cash_flow_account_link' => $shareholders && ($overrides['cash_flow_account_link'] ?? false),
            'shareholder_document_upload' => $shareholders && $visibleCompanies !== [] && ($overrides['shareholder_document_upload'] ?? false),
            'shareholder_document_companies' => $shareholders ? $visibleCompanies : [],
        ];
    }

    public function scopePortalAccounts(Builder $query): Builder
    {
        return $query->whereNotIn('role', array_column(self::EXTERNAL_ROLES, 'value'));
    }
}
