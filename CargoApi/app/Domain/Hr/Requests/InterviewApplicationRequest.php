<?php

declare(strict_types=1);

namespace App\Domain\Hr\Requests;

use App\Domain\Shared\Http\Requests\ApiFormRequest;
use Illuminate\Validation\Rule;

class InterviewApplicationRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:254'],
            'phone' => ['nullable', 'string', 'max:40'],
            'role' => ['required', 'ulid'],
            'education' => ['required', Rule::in(['Secondary school', 'Vocational or technical', 'Some college', 'College degree', 'Postgraduate degree', 'Other'])],
            'school' => ['nullable', 'string', 'max:180'],
            'years' => ['required', Rule::in(['None yet', 'Under 1 year', '1–3 years', '4–7 years', '8+ years'])],
            'experience' => ['nullable', 'string', 'max:1600'],
            'licenseStatus' => ['required', Rule::in(['Current', 'Expired', 'In progress', 'None', 'Not applicable'])],
            'licenseClass' => ['nullable', 'string', 'max:100'],
            'licenseExpiry' => ['nullable', 'date_format:Y-m-d'],
            'acknowledged' => ['required', 'accepted'],
        ];
    }
}
