<?php

declare(strict_types=1);

namespace App\Domain\Hr\Resources;

use App\Domain\Hr\Models\Employee;
use App\Domain\Hr\Services\PhotoStore;
use App\Domain\Identity\Support\DriverContact;
use App\Domain\Shared\Enums\PayrollScope;
use App\Domain\Shared\Http\Resources\ApiResource;
use Illuminate\Http\Request;

/** @mixin Employee */
class EmployeeResource extends ApiResource
{
    public function toArray(Request $request): array
    {
        $contract = $this->contractOn();
        $office = $this->contractOn(scope: PayrollScope::Office);
        $crew = $this->contractOn(scope: PayrollScope::Crew);

        return [
            'id' => $this->id,
            'employee_no' => $this->employee_no,
            'first_name' => $this->first_name,
            'last_name' => $this->last_name,
            'middle_name' => $this->middle_name,
            'full_name' => $this->fullName(),
            'position' => $this->position,
            'position_id' => $this->position_id,
            'additional_positions' => $this->additionalJobs()->sortBy('name')->map->only(['id', 'name'])->values(),
            'department' => $this->department,
            'employment_type' => $this->employment_type->value,
            'employment_type_label' => $this->employment_type->label(),
            'status' => $this->status->value,
            'hired_on' => $this->hired_on?->toDateString(),
            'birth_date' => $this->birth_date?->toDateString(),
            'contact' => $this->contact,
            'blood_type' => $this->blood_type,
            'religion' => $this->religion,
            'email' => $this->email,
            'address' => $this->address,
            'emergency_contact' => $this->emergency_contact,
            'emergency_phone' => $this->emergency_phone,
            'pay_basis' => $contract?->pay_basis?->value,
            'pay_basis_label' => $contract?->pay_basis?->label(),
            'pay_basis_detail' => $contract?->pay_basis?->detail(),
            'amount_cents' => (int) ($contract?->amount_cents ?? 0),
            'pay_summary' => $contract?->summary(),
            'contract_id' => $contract?->getKey(),
            'contract_effective_from' => $contract?->effective_from?->toDateString(),
            'has_contract' => $contract !== null,
            'office_pay' => $office === null ? null : [
                'amount_cents' => $office->amount_cents, 'effective_from' => $office->effective_from?->toDateString(),
            ],
            'crew_pay' => $crew === null ? null : [
                'amount_cents' => $crew->amount_cents, 'effective_from' => $crew->effective_from?->toDateString(),
                'pay_basis' => $crew->pay_basis->value, 'pay_basis_label' => $crew->pay_basis->label(),
            ],

            'sss_enrolled' => (bool) $this->sss_enrolled,
            'withholding_tax_enabled' => (bool) $this->withholding_tax_enabled,
            'philhealth_enrolled' => (bool) $this->philhealth_enrolled,
            'pagibig_enrolled' => (bool) $this->pagibig_enrolled,
            'has_statutory_exemption' => $this->hasStatutoryExemption(),

            'paid_per_unit_worked' => $this->paidPerUnitWorked(),
            'photo_url' => app(PhotoStore::class)->url($this->photo_path),
            'position_drives' => (bool) ($this->jobPosition?->drives ?? false),
            'licence_no' => $this->driver?->licence_no,
            'licence_expiry' => $this->driver?->licence_expiry?->toDateString(),

            'driver_id' => $this->driver_id,
            'driver_name' => $this->driver?->name,
            'user_id' => $this->user_id,
            'account_email' => $this->user?->usesInternalDriverLogin() ? null : $this->user?->email,
            'internal_driver_login' => $this->user?->usesInternalDriverLogin() ?? false,
            'employee_number_login' => config('cargo.internal_driver_sign_in') && $this->canUseEmployeeNumber()
                && (! $this->user_id || ($this->user?->usesInternalDriverLogin() && $this->user->role === $this->contactLoginRole()->value)),
            'can_enable_driver_login' => config('cargo.internal_driver_sign_in') === true
                && $this->user_id === null && $this->isActive() && (DriverContact::isValid($this->contact) || $this->canUseEmployeeNumber()),
            'password_setup' => match (true) {
                ! $this->user?->must_change_password => null,
                $this->user->temporary_password_expires_at === null => 'unissued',
                $this->user->temporary_password_expires_at->isPast() => 'expired',
                default => 'pending',
            },
            'can_reset_password' => $this->isActive() && $request->user() && $this->user?->canReceiveStaffPasswordFrom($request->user()),
            'has_account' => $this->user_id !== null,
            'role' => $this->user?->role,
            'role_label' => $this->user?->roleLabel(),
            'notes' => $this->notes,

            ...$this->stamps(),
        ];
    }
}
