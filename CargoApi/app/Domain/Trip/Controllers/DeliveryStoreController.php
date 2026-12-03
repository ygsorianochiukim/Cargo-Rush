<?php

declare(strict_types=1);

namespace App\Domain\Trip\Controllers;

use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Trip\Models\DeliveryStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Validation\Rule;

class DeliveryStoreController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['status' => ['sometimes', Rule::in(['active', 'inactive'])]]);

        $stores = DeliveryStore::query()
            ->when(isset($filters['status']), fn ($query) => $query->where('status', $filters['status']))
            ->orderBy('name')->orderBy('id')
            ->paginate($this->perPage($request));

        return $this->collection(JsonResource::collection($stores), $stores);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->item(new JsonResource(DeliveryStore::create($this->validated($request))), status: 201);
    }

    public function update(Request $request, DeliveryStore $store): JsonResponse
    {
        $store->update($this->validated($request));

        return $this->item(new JsonResource($store));
    }

    private function validated(Request $request): array
    {
        $presence = $request->isMethod('POST') ? ['required'] : ['sometimes', 'required'];

        return $request->validate([
            'name' => ['nullable', 'string', 'max:120'],
            'store_number' => [...$presence, 'string', 'max:40', 'regex:/\A[0-9]+\z/'],
            'address' => ['nullable', 'string', 'max:160'],
            'contact' => ['nullable', 'string', 'max:120'],
            'latitude' => ['present_with:longitude', 'required_with:longitude', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['present_with:latitude', 'required_with:latitude', 'nullable', 'numeric', 'between:-180,180'],
            'status' => ['sometimes', Rule::in(['active', 'inactive'])],
        ], ['store_number.regex' => 'Use digits 0–9 only.']);
    }
}
