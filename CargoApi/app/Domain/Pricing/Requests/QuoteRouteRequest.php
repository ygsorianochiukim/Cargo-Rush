<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Requests;

use App\Domain\Shared\Http\Requests\ApiFormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class QuoteRouteRequest extends ApiFormRequest
{
    public function rules(): array
    {
        return $this->routeRules(true);
    }

    protected function routeRules(bool $required): array
    {
        return [
            'origin' => [Rule::requiredIf($required), 'array:lat,lng'],
            'origin.lat' => [Rule::requiredIf($required), 'numeric', 'between:-90,90'],
            'origin.lng' => [Rule::requiredIf($required), 'numeric', 'between:-180,180'],
            'destination' => [Rule::requiredIf($required), 'array:lat,lng'],
            'destination.lat' => [Rule::requiredIf($required), 'numeric', 'between:-90,90'],
            'destination.lng' => [Rule::requiredIf($required), 'numeric', 'between:-180,180'],
        ];
    }

    /** @return array{float, float, float, float} */
    public function routeCoordinates(): array
    {
        $origin = $this->validated('origin');
        $destination = $this->validated('destination');
        $fromLat = (float) $origin['lat'];
        $fromLng = (float) $origin['lng'];
        $toLat = (float) $destination['lat'];
        $toLng = (float) $destination['lng'];
        if ($fromLat === $toLat && $fromLng === $toLng) {
            throw ValidationException::withMessages(['destination' => 'Choose a delivery location different from pickup.']);
        }

        return [$fromLat, $fromLng, $toLat, $toLng];
    }
}
