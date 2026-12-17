<?php

declare(strict_types=1);

namespace App\Domain\Trip\Controllers;

use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Trip\Models\DeliveryStore;
use App\Domain\Trip\Resources\MobileDeliveryStoreResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class MobileDeliveryStoreController extends ApiController
{
    private const NUMBER_RULES = ['string', 'max:40', 'regex:/\A[0-9]+\z/'];

    private const LOCATION_RULES = [
        'latitude' => ['required', 'numeric', 'between:-90,90'],
        'longitude' => ['required', 'numeric', 'between:-180,180'],
    ];

    private const PHOTO_RULES = ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'];

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate(['store_number' => ['sometimes', 'required', ...self::NUMBER_RULES]]);
        $stores = DeliveryStore::query()
            ->when(isset($filters['store_number']), fn ($query) => $query->where('store_number', 'like', $filters['store_number'].'%'))
            ->orderBy('store_number')->orderBy('name')->orderBy('id')
            ->paginate($this->perPage($request));

        return $this->collection(MobileDeliveryStoreResource::collection($stores), $stores);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'store_number' => ['required', ...self::NUMBER_RULES],
            'name' => ['nullable', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:160'],
            ...self::LOCATION_RULES,
            'photo' => self::PHOTO_RULES,
        ]);
        $companyId = $request->user()->company_id;

        $store = $this->savePhoto($data['photo'], $companyId, function (string $path) use ($data, $companyId): DeliveryStore {
            // Serialize registrations in this company, even when the number has no row yet.
            Company::query()->whereKey($companyId)->lockForUpdate()->firstOrFail();
            if (DeliveryStore::query()->where('store_number', $data['store_number'])->exists()) {
                throw ValidationException::withMessages(['store_number' => 'This store number is already registered. Open it from the store list.']);
            }

            $store = new DeliveryStore(Arr::except($data, 'photo'));
            $store->photo_path = $path;
            $store->save();

            return $store;
        });

        return $this->item(new MobileDeliveryStoreResource($store), status: 201);
    }

    public function updateLocation(Request $request, DeliveryStore $store): JsonResponse
    {
        $location = $request->validate(self::LOCATION_RULES);
        DeliveryStore::query()->whereKey($store->getKey())->update($location);

        return $this->item(new MobileDeliveryStoreResource($store->refresh()));
    }

    public function photo(DeliveryStore $store): StreamedResponse
    {
        $disk = Storage::disk('local');
        abort_unless($store->photo_path !== null && $disk->exists($store->photo_path), 404);

        return $disk->response($store->photo_path, headers: ['Cache-Control' => 'private, no-store']);
    }

    public function attachPhoto(Request $request, DeliveryStore $store): JsonResponse
    {
        $data = $request->validate([...self::LOCATION_RULES, 'photo' => self::PHOTO_RULES]);

        $saved = $this->savePhoto($data['photo'], $store->company_id, function (string $path) use ($data, $store): DeliveryStore {
            $locked = DeliveryStore::query()->whereKey($store->getKey())->lockForUpdate()->firstOrFail();
            abort_if($locked->photo_path !== null, 409, 'This store already has a photo.');
            $locked->fill(Arr::only($data, array_keys(self::LOCATION_RULES)));
            $locked->photo_path = $path;
            $locked->save();

            return $locked;
        });

        return $this->item(new MobileDeliveryStoreResource($saved));
    }

    private function savePhoto(UploadedFile $photo, string $companyId, callable $save): DeliveryStore
    {
        $path = $photo->store('delivery-stores/'.$companyId, 'local');
        abort_if($path === false, 500, 'Could not save the store photo.');

        try {
            return DB::transaction(fn () => $save($path));
        } catch (Throwable $error) {
            Storage::disk('local')->delete($path);

            throw $error;
        }
    }
}
