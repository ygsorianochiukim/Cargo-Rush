<?php

declare(strict_types=1);

namespace App\Domain\Trip\Controllers;

use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Trip\Models\Trip;
use App\Domain\Trip\Resources\AssignedTripResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AssignedTripController extends ApiController
{
    public function helper(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->canViewHelperTrips(), 403);

        return $this->assignments($user->driver->id, false);
    }

    public function driver(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->hasFleetTrips() && $user->driver->company_id === $user->company_id, 403);

        return $this->assignments($user->driver->id, true);
    }

    private function assignments(string $crewId, bool $includeDriving): JsonResponse
    {
        $trips = Trip::query()
            ->where(function (Builder $query) use ($crewId, $includeDriving): void {
                $query->whereHas('helpers', fn (Builder $helpers) => $helpers->whereKey($crewId));
                if ($includeDriving) {
                    $query->orWhere('driver_id', $crewId);
                }
            })
            ->with([
                'customer:id,name', 'driver:id,name', 'vehicle:id,plate',
                'helpers:id,name', 'truckerDriver:id,name', 'truckerVehicle:id,plate',
            ])
            ->whereIn('trips.status', [
                StatusValue::Pending, StatusValue::Scheduled, StatusValue::Assigned,
                StatusValue::InTransit, StatusValue::Overdue,
            ])
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [StatusValue::InTransit->value])
            ->orderBy('scheduled_at')
            ->orderBy('trips.id')
            ->get();

        return $this->collection(AssignedTripResource::collection($trips), $trips);
    }
}
