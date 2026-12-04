<?php

declare(strict_types=1);

namespace App\Domain\Trip\Requests;

class DeliverFleetTripRequest extends DeliverTripRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'trip_id' => ['sometimes', 'ulid'],
            'end_odometer_photo' => ['required_with:trip_id', 'image', 'mimes:jpeg,jpg,png,webp', 'max:8192'],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'end_odometer_photo.required_with' => 'Add a photo of the ending odometer before confirming delivery.',
            'end_odometer_photo.mimes' => 'Use a JPG, PNG, or WebP odometer photo.',
        ];
    }
}
