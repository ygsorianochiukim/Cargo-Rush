<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Controllers;

use App\Domain\Pricing\Models\PublishedRateBook;
use App\Domain\Pricing\Models\TruckSize;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PublishedPricingController extends ApiController
{
    public function show(Tenant $tenant): JsonResponse
    {
        $book = PublishedRateBook::query()->find(PublishedRateBook::ROAD2GO_2026);

        return $this->payload([
            ...$this->preferences($tenant, $book !== null),
            'catalog' => $book?->only(['id', 'label', 'rates']),
        ]);
    }

    public function settings(Tenant $tenant): JsonResponse
    {
        return $this->payload($this->preferences($tenant, $this->available()));
    }

    public function saveSettings(Request $request, Tenant $tenant): JsonResponse
    {
        $company = $tenant->company();
        abort_if($company === null, 403);

        $data = $request->validate(['default_source' => ['required', 'string', Rule::in(['published', 'distance', 'per-km'])]]);
        $available = $this->available();
        if ($data['default_source'] === 'published' && ! $available) {
            throw ValidationException::withMessages(['default_source' => 'Load the Road2Go 2026 rate book before selecting it.']);
        }

        $company->forceFill(['default_quote_source' => $data['default_source']])->saveOrFail();

        return $this->payload($this->preferences($tenant, $available));
    }

    private function available(): bool
    {
        return PublishedRateBook::query()->whereKey(PublishedRateBook::ROAD2GO_2026)->exists();
    }

    private function preferences(Tenant $tenant, bool $available): array
    {
        $company = $tenant->company();
        abort_if($company === null, 403);

        $default = $company->default_quote_source;
        if ($default === null && TruckSize::query()->where('company_id', $company->id)->active()
            ->whereNotNull('quotation_per_km_cents')->exists()) {
            $default = 'per-km';
        }

        return [
            'available' => $available,
            'default_source' => $default === 'per-km' ? 'per-km' : ($available ? ($default ?? 'published') : 'distance'),
        ];
    }
}
