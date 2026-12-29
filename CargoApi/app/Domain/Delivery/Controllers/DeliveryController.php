<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Controllers;

use App\Domain\Delivery\Models\DeliveryLog;
use App\Domain\Delivery\Requests\DeliveryFuelEntryRequest;
use App\Domain\Delivery\Requests\DeliveryFuelRequest;
use App\Domain\Delivery\Requests\ProofOfDeliveryRequest;
use App\Domain\Delivery\Resources\DeliveryFuelEntryResource;
use App\Domain\Delivery\Resources\DeliveryLogResource;
use App\Domain\Delivery\Services\DeliveryFuelService;
use App\Domain\Delivery\Services\DeliveryService;
use App\Domain\Delivery\Services\TripCostPostingService;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Http\Controllers\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DeliveryController extends ApiController
{
    public function __construct(private readonly DeliveryService $deliveries) {}

    public function index(Request $request): JsonResponse
    {
        $page = $this->deliveries->paginate($this->filters($request), $this->perPage($request));

        return $this->collection(DeliveryLogResource::collection($page), $page);
    }

    public function show(DeliveryLog $delivery): JsonResponse
    {
        return $this->item(new DeliveryLogResource($delivery));
    }

    public function proof(ProofOfDeliveryRequest $request, DeliveryLog $delivery): JsonResponse
    {
        $this->assertTheirs($request, $delivery);

        return $this->item(new DeliveryLogResource(
            $this->deliveries->attachProof($delivery, $request->toProof()),
        ));
    }

    public function fuel(DeliveryFuelRequest $request, DeliveryLog $delivery, DeliveryFuelService $fuel): JsonResponse
    {
        $this->assertTheirs($request, $delivery);

        return $this->item(new DeliveryLogResource($fuel->updateLegacy($delivery, $request->fuel())));
    }

    public function fuelHistory(Request $request, DeliveryLog $delivery, DeliveryFuelService $fuel): JsonResponse
    {
        $this->assertTheirs($request, $delivery);
        $entries = $fuel->history($delivery);

        return $this->collection(DeliveryFuelEntryResource::collection($entries), $entries);
    }

    public function addFuelEntry(DeliveryFuelEntryRequest $request, DeliveryLog $delivery, DeliveryFuelService $fuel): JsonResponse
    {
        $this->assertTheirs($request, $delivery);

        return $this->item(new DeliveryLogResource($fuel->save($delivery, $request->entry())), status: 201);
    }

    public function updateFuelEntry(DeliveryFuelEntryRequest $request, DeliveryLog $delivery, string $entry, DeliveryFuelService $fuel): JsonResponse
    {
        $this->assertTheirs($request, $delivery);

        return $this->item(new DeliveryLogResource($fuel->save($delivery, $request->entry(), $entry)));
    }

    public function toll(Request $request, DeliveryLog $delivery, TripCostPostingService $costs): JsonResponse
    {
        $this->assertTheirs($request, $delivery);
        $data = $request->validate([
            'toll_cents' => ['present', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'toll_receipt_no' => ['nullable', 'string', 'max:60'],
        ]);

        return $this->item(new DeliveryLogResource($costs->updateToll($delivery, $data)));
    }

    public function dispatchSlip(Request $request, DeliveryLog $delivery): JsonResponse
    {
        $this->assertTheirs($request, $delivery);
        abort_unless($delivery->trip?->customer?->isSafeexpress(), 422, 'Dispatch slip numbers are available for Safe Express deliveries.');
        $delivery->update($request->validate([
            'dispatch_slip_number' => ['present', 'nullable', 'string', 'max:60'],
        ]));

        return $this->item(new DeliveryLogResource($delivery->refresh()));
    }

    public function demurrage(Request $request, DeliveryLog $delivery): JsonResponse
    {
        $this->assertTheirs($request, $delivery);
        abort_unless($delivery->trip?->customer?->isSafeexpress(), 422, 'Demurrage time is available for Safeexpress deliveries.');
        abort_unless($delivery->status === StatusValue::Delivered, 422, 'Record demurrage time after delivery.');
        $delivery->update($request->validate([
            'demurrage_minutes' => ['present', 'nullable', 'integer', 'between:0,2147483647'],
        ]));

        return $this->item(new DeliveryLogResource($delivery->refresh()));
    }

    public function drops(Request $request, DeliveryLog $delivery): JsonResponse
    {
        $this->assertTheirs($request, $delivery);
        abort_unless($delivery->trip?->customer?->isSafeexpress(), 422, 'Drop counts are available for Safeexpress deliveries.');
        abort_unless($delivery->status === StatusValue::Delivered, 422, 'Record the number of drops after delivery.');
        $delivery->update($request->validate([
            'drop_count' => ['present', 'nullable', 'integer', 'between:0,65535'],
        ]));

        return $this->item(new DeliveryLogResource($delivery->refresh()));
    }

    public function stripping(Request $request, DeliveryLog $delivery): JsonResponse
    {
        $this->assertTheirs($request, $delivery);
        abort_unless($delivery->trip?->customer?->isSafeexpress(), 422, 'Stripping is available for SafeExpress deliveries.');
        abort_unless($delivery->status === StatusValue::Delivered, 422, 'Record stripping after delivery.');
        $delivery->update($request->validate([
            'stripping_box_count' => ['present', 'nullable', 'required_with:stripping_rate_cents', 'integer', 'between:1,65535'],
            'stripping_rate_cents' => ['present', 'nullable', 'required_with:stripping_box_count', 'integer', 'between:1,100000000'],
        ]));

        return $this->item(new DeliveryLogResource($delivery->refresh()));
    }

    public function odometer(Request $request, DeliveryLog $delivery): JsonResponse
    {
        $this->assertTheirs($request, $delivery);
        $reading = $request->validate(['end_odometer_km' => ['present', 'nullable', 'integer', 'between:0,9999999']]);

        DB::transaction(function () use ($delivery, $reading): void {
            $trip = $delivery->trip()->lockForUpdate()->firstOrFail();
            abort_unless($trip->status === StatusValue::Delivered, 422, 'Record the ending odometer after delivery.');
            abort_if($trip->end_odometer_photo_path !== null, 422, 'This reading was recorded from the driver’s photo.');

            $start = $trip->start_odometer_km ?? $trip->pre_trip_odometer_km;
            $end = $reading['end_odometer_km'];
            if ($end !== null && $start !== null && $end < $start) {
                throw ValidationException::withMessages(['end_odometer_km' => 'The ending odometer must be at least the starting reading.']);
            }

            $trip->update($reading);
        });

        return $this->item(new DeliveryLogResource($delivery->refresh()));
    }

    public function report(): JsonResponse
    {
        return $this->payload($this->deliveries->report());
    }

    private function assertTheirs(Request $request, DeliveryLog $delivery): void
    {
        $user = $request->user();
        $trip = $delivery->trip;

        $theirs = match ($user->role) {
            Role::Driver->value => $trip !== null && $trip->isCrewedBy($user->driver?->getKey()),
            Role::Trucker->value => $trip !== null && $trip->trucker_id !== null
                && $trip->trucker_id === $user->trucker?->getKey(),
            Role::TruckerDriver->value => $trip !== null && $trip->trucker_driver_id !== null
                && $trip->trucker_driver_id === $user->truckerDriver?->getKey(),
            default => true,
        };

        abort_unless($theirs, 404, 'That delivery is not yours.');
    }
}
