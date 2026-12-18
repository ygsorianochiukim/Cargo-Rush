<?php

declare(strict_types=1);

namespace App\Domain\Hr\Requests;

use App\Domain\Driver\Models\Driver;
use App\Domain\Hr\DTO\EmployeeData;
use App\Domain\Hr\DTO\LicenceData;
use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\Position;
use App\Domain\Shared\Enums\CrewRole;
use App\Domain\Shared\Enums\EmploymentType;
use App\Domain\Shared\Enums\PayBasis;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Http\Requests\ApiFormRequest;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class EmployeeRequest extends ApiFormRequest
{
    public const RELIGIONS = [
        'Roman Catholic',
        'Iglesia ni Cristo',
        'Islam',
        'Evangelical Christian',
        'Born Again Christian',
        'Aglipayan',
        'Seventh-day Adventist',
        'Baptist',
        'Jehovah’s Witness',
        'Latter-day Saints',
        'Buddhism',
        'Other',
        'Prefer not to say',
    ];

    protected function prepareForValidation(): void
    {
        foreach (['additional_position_ids', 'office_pay', 'crew_pay'] as $field) {
            $value = $this->input($field);
            if (is_string($value)) {
                $this->merge([$field => json_decode($value, true) ?? $value]);
            }
        }
    }

    public function rules(): array
    {
        $required = $this->requiredOnCreate();
        $employee = $this->employee();

        return [
            'employee_no' => [
                'sometimes', 'string', 'max:30',
                Rule::unique('employees', 'employee_no')->ignore($employee?->id)->whereNull('deleted_at'),
            ],
            'first_name' => [$required, 'string', 'max:60'],
            'last_name' => [$required, 'string', 'max:60'],
            'middle_name' => ['nullable', 'string', 'max:60'],
            'position' => [
                $this->creating() ? 'required_without:position_id' : 'sometimes',
                'string',
                'max:60',
            ],
            'position_id' => [
                'nullable', 'string',
                Rule::exists('positions', 'id')
                    ->where('company_id', app(Tenant::class)->id())
                    ->whereNull('deleted_at'),
            ],
            'additional_position_ids' => ['sometimes', 'array', 'list'],
            'additional_position_ids.*' => [
                'required', 'string', 'distinct',
                Rule::exists('positions', 'id')
                    ->where('company_id', app(Tenant::class)->id())
                    ->whereNull('deleted_at'),
            ],
            'department' => ['nullable', 'string', 'max:60'],
            'employment_type' => ['sometimes', Rule::in(EmploymentType::values())],
            'status' => ['sometimes', Rule::in([StatusValue::Active->value, StatusValue::Inactive->value])],
            'hired_on' => [$required, 'date'],
            'birth_date' => ['nullable', 'date', 'before:today'],
            'contact' => [$this->isDriverPosition() ? 'nullable' : $required, 'string', 'max:40'],
            'blood_type' => ['nullable', Rule::in(['A+', 'A-', 'B+', 'B-', 'AB+', 'AB-', 'O+', 'O-'])],
            'religion' => ['nullable', Rule::in(self::RELIGIONS)],
            'email' => ['nullable', 'email', 'max:120'],
            'address' => ['nullable', 'string', 'max:255'],
            'emergency_contact' => ['nullable', 'string', 'max:80'],
            'emergency_phone' => ['nullable', 'string', 'max:40'],
            'pay_basis' => ['sometimes', Rule::enum(PayBasis::class)],
            'amount_cents' => ['sometimes', 'integer', 'min:0'],
            'effective_from' => ['sometimes', 'date'],
            'office_pay' => ['sometimes', 'array:amount_cents,effective_from'],
            'office_pay.amount_cents' => ['required_with:office_pay', 'integer', 'min:0'],
            'office_pay.effective_from' => ['sometimes', 'date'],
            'crew_pay' => ['sometimes', 'array:amount_cents,pay_basis,effective_from'],
            'crew_pay.amount_cents' => ['required_with:crew_pay', 'integer', 'min:0'],
            'crew_pay.pay_basis' => ['sometimes', Rule::enum(PayBasis::class)],
            'crew_pay.effective_from' => ['sometimes', 'date'],

            'sss_enrolled' => ['sometimes', 'boolean'],
            'withholding_tax_enabled' => ['sometimes', 'boolean'],
            'philhealth_enrolled' => ['sometimes', 'boolean'],
            'pagibig_enrolled' => ['sometimes', 'boolean'],

            'licence_no' => [$this->licenceRequired() ? 'required' : 'nullable', 'string', 'max:40'],
            'licence_expiry' => [$this->licenceRequired() ? 'required' : 'nullable', 'date'],

            'notes' => ['nullable', 'string', 'max:255'],
            'photo' => [
                'nullable', 'image',
                'max:'.(int) config('cargo.hr.photo_max_kb'),
            ],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $licence = $this->string('licence_no')->trim()->value();

                if ($licence === '' || $validator->errors()->has('licence_no')) {
                    return;
                }

                $driverId = Driver::query()->where('licence_no', $licence)->value('id');

                if ($driverId === null) {
                    return;
                }

                $heldBy = Employee::query()
                    ->where('driver_id', $driverId)
                    ->whereKeyNot($this->employee()?->id)
                    ->value('employee_no');

                if ($heldBy !== null) {
                    $validator->errors()->add(
                        'licence_no',
                        "That licence is already on employee {$heldBy}'s record.",
                    );
                }
            },
        ];
    }

    public function messages(): array
    {
        return [
            'licence_no.required' => 'A driver needs their licence number.',
            'licence_expiry.required' => 'A driver needs their licence expiry date.',
            'amount_cents.integer' => 'Send the pay in centavos as a whole number, not pesos.',
            'photo.max' => 'That photograph is too large. An ID photo, not a portrait session.',
        ];
    }

    public function toData(): EmployeeData
    {
        $data = collect($this->validated())->except(['photo', 'licence_no', 'licence_expiry'])->all();
        if (array_key_exists('contact', $data) || $this->creating()) {
            $data['contact'] ??= '';
        }

        return EmployeeData::fromArray($data);
    }

    public function toLicence(): ?LicenceData
    {
        $licence = collect($this->validated())->only(['licence_no', 'licence_expiry'])->all();

        return $licence === [] ? null : LicenceData::fromArray($licence);
    }

    public function photo(): ?UploadedFile
    {
        $photo = $this->file('photo');

        return $photo instanceof UploadedFile ? $photo : null;
    }

    private function licenceRequired(): bool
    {
        return $this->isDriverPosition() && blank($this->employee()?->driver?->licence_no);
    }

    private function isDriverPosition(): bool
    {
        $primary = $this->input('position_id', $this->employee()?->position_id);
        $additional = $this->input('additional_position_ids', $this->employee()?->additional_position_ids ?? []);
        $ids = array_values(array_filter([$primary, ...(array) $additional], 'is_string'));

        return $ids !== [] && Position::query()->whereKey($ids)->get()->contains(fn (Position $job) => $job->crewRole() === CrewRole::Driver);
    }

    private function employee(): ?Employee
    {
        $employee = $this->route('employee');

        return $employee instanceof Employee ? $employee : null;
    }
}
