<?php

declare(strict_types=1);

namespace App\Domain\Trip\Requests;

use App\Domain\Shared\Http\Requests\ApiFormRequest;

class StartTripRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return [
            'location' => ['nullable', 'string', 'max:255'],
            'odometer_photo' => ['required', 'image', 'max:8192'],
        ];
    }

    public function messages(): array
    {
        return [
            'odometer_photo.required' => 'Take a photo of the truck odometer before starting this trip.',
        ];
    }
}
