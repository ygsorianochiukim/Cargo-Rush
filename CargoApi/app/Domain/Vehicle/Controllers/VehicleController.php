<?php

declare(strict_types=1);

namespace App\Domain\Vehicle\Controllers;

use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Trucker\Models\Trucker;
use App\Domain\Vehicle\Models\Vehicle;
use App\Domain\Vehicle\Requests\MaintenanceJobRequest;
use App\Domain\Vehicle\Requests\VehicleRequest;
use App\Domain\Vehicle\Resources\MaintenanceJobResource;
use App\Domain\Vehicle\Resources\VehicleResource;
use App\Domain\Vehicle\Services\MaintenanceService;
use App\Domain\Vehicle\Services\VehicleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class VehicleController extends ApiController
{
    public function __construct(
        private readonly VehicleService $vehicles,
        private readonly MaintenanceService $maintenance,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $page = $this->vehicles->paginate($this->filters($request), $this->perPage($request));

        return $this->collection(VehicleResource::collection($page), $page);
    }

    public function show(Vehicle $vehicle): JsonResponse
    {
        return $this->item(new VehicleResource($vehicle->loadMissing('ownerPartner:id,name')));
    }

    public function owners(Request $request): JsonResponse
    {
        $owners = Trucker::query()->select([
            'id', 'name', 'business_name', 'phone',
            'trip_ticket_email', 'trip_ticket_cc_email', 'billing_email', 'billing_cc_email',
        ]);
        if ($request->user()->hasPermission('truckers.manage')) {
            $owners->addSelect(['login_username' => User::query()->select('username')->whereColumn('users.id', 'truckers.user_id')]);
        }
        $page = $owners->orderBy('name')->orderBy('id')->paginate($this->perPage($request));

        return $this->payload($page->items(), [
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ]);
    }

    public function store(VehicleRequest $request): JsonResponse
    {
        $vehicle = $this->vehicles->create($request->toData())->loadMissing('ownerPartner:id,name');

        return $this->item(new VehicleResource($vehicle), status: 201);
    }

    public function update(VehicleRequest $request, Vehicle $vehicle): JsonResponse
    {
        $vehicle = $this->vehicles->update($vehicle, $request->toData())->loadMissing('ownerPartner:id,name');

        return $this->item(new VehicleResource($vehicle));
    }

    public function destroy(Vehicle $vehicle): JsonResponse
    {
        $this->vehicles->delete($vehicle);

        return $this->noContent();
    }

    public function status(Request $request, Vehicle $vehicle): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(StatusValue::values())],
        ]);

        return $this->item(new VehicleResource(
            $this->vehicles->setStatus($vehicle, StatusValue::from($validated['status']))
        ));
    }

    public function maintenance(Vehicle $vehicle): JsonResponse
    {
        $jobs = $vehicle->maintenanceJobs()
            ->with(['vehicle:id,plate,odometer_km', 'supplier:id,name'])
            ->orderByDesc('completed_on')
            ->orderBy('due_at')
            ->get();

        return $this->collection(MaintenanceJobResource::collection($jobs), $jobs);
    }

    public function storeMaintenance(MaintenanceJobRequest $request, Vehicle $vehicle): JsonResponse
    {
        $job = $this->maintenance->save($vehicle, $request->toAttributes());

        return $this->item(
            new MaintenanceJobResource($job->load(['vehicle:id,plate,odometer_km', 'supplier:id,name'])),
            status: 201,
        );
    }

    public function updateMaintenance(
        MaintenanceJobRequest $request,
        Vehicle $vehicle,
        string $jobId,
    ): JsonResponse {
        $job = $vehicle->maintenanceJobs()->findOrFail($jobId);

        $job = $this->maintenance->save($vehicle, $request->toAttributes(), $job);

        return $this->item(
            new MaintenanceJobResource($job->load(['vehicle:id,plate,odometer_km', 'supplier:id,name'])),
        );
    }

    public function destroyMaintenance(Vehicle $vehicle, string $jobId): JsonResponse
    {
        $this->maintenance->remove($vehicle->maintenanceJobs()->findOrFail($jobId));

        return $this->noContent();
    }
}
