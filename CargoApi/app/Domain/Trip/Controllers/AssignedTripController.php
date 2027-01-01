<?php

declare(strict_types=1);

namespace App\Domain\Trip\Controllers;

use App\Domain\Delivery\Models\DeliveryLog;
use App\Domain\Driver\Models\Driver;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Services\DriverPayService;
use App\Domain\Payroll\Support\PayrollCalendar;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trip\Models\Trip;
use App\Domain\Trip\Resources\AssignedTripResource;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AssignedTripController extends ApiController
{
    private const TRIP_DATE = 'COALESCE(delivered_at, scheduled_at)';

    public function helper(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->canViewHelperTrips(), 403);

        return $this->assignments($request, $user->driver->id, false);
    }

    public function driver(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->hasFleetTrips() && $user->driver->company_id === $user->company_id, 403);

        return $this->assignments($request, $user->driver->id, true);
    }

    public function cutoffs(Request $request, Tenant $tenant, DriverPayService $pay): JsonResponse
    {
        $user = $request->user();
        $driver = $user->hasFleetTrips() && $user->driver->company_id === $user->company_id
            && $user->hasPermission('trips.view');
        abort_unless($driver || $user->canViewHelperTrips(), 403);
        $validated = $request->validate(['month' => ['sometimes', 'date_format:Y-m']]);
        $crewIds = $this->historyIds($user, $user->driver->id);
        $history = $this->completedTrips($crewIds);
        $calendar = PayrollCalendar::for($tenant->company());

        // A late-month delivery may belong to the following month's first cutoff.
        $cutoffMonth = static function (?string $timestamp) use ($calendar): ?string {
            if ($timestamp === null) {
                return null;
            }
            $day = Carbon::parse($timestamp);

            return $calendar->between($day, $day)[0]->end->format('Y-m');
        };
        $date = DB::raw(self::TRIP_DATE);
        $month = $validated['month'] ?? $cutoffMonth((clone $history)->max($date)) ?? now()->format('Y-m');
        $first = Carbon::parse($month.'-01');
        $periods = $calendar->inMonth($first->year, $first->month);
        $start = $periods[0]->start;
        $until = end($periods)->end->copy()->addDay();
        $previous = (clone $history)->where($date, '<', $start)->max($date);
        $next = (clone $history)->where($date, '>=', $until)->min($date);
        $trips = $history->where($date, '>=', $start)->where($date, '<', $until)
            ->with(['vehicle:id,plate', 'truckerVehicle:id,plate'])
            ->orderByDesc($date)->orderByDesc('trips.id')->get();

        // A verified history link shares trips only. Never read the other login's pay.
        $payRows = collect();
        if ($driver && $trips->isNotEmpty()) {
            $employees = DriverPayService::employeesFor($user);
            if ($employees->count() === 1 && $employees->first()->driver_id === $user->driver->id) {
                $payRows = collect($pay->tripCutoffs($employees->first(), $first, $first->copy()->endOfMonth()))
                    ->pluck('trips')->flatten(1)->keyBy('id');
            }
        }

        $groups = [];
        foreach ($trips as $trip) {
            $day = ($trip->delivered_at ?? $trip->scheduled_at)->toDateString();
            foreach ($periods as $period) {
                $end = $period->end->toDateString();
                if ($day < $period->start->toDateString() || $day > $end) {
                    continue;
                }
                $groups[$end] ??= ['end' => $end, 'label' => $period->label(), 'trips' => []];
                $row = $payRows->get($trip->id);
                $groups[$end]['trips'][] = [
                    'id' => $trip->id, 'reference' => $trip->reference, 'on' => $day,
                    'origin' => $trip->origin, 'destination' => $trip->destination,
                    'plate' => $trip->truckerVehicle?->plate ?? $trip->vehicle?->plate,
                    'assignment_role' => in_array($trip->driver_id, $crewIds, true) ? 'driver' : 'helper',
                    'start_odometer_km' => $trip->start_odometer_km, 'end_odometer_km' => $trip->end_odometer_km,
                    'counted' => $row['counted'] ?? null, 'pay_cents' => $row['pay_cents'] ?? null,
                    'paid_on_run' => $row['paid_on_run'] ?? null, 'paid_on_run_status' => $row['paid_on_run_status'] ?? null,
                ];
                break;
            }
        }

        return $this->payload([
            'month' => $month, 'previous_month' => $cutoffMonth($previous), 'next_month' => $cutoffMonth($next),
            'cutoffs' => array_values($groups),
        ]);
    }

    private function completedTrips(array $crewIds): Builder
    {
        $deliveries = DeliveryLog::query()->select('trip_id')
            ->selectRaw('MAX(delivered_at) as delivered_at')->groupBy('trip_id');

        return Trip::query()
            ->where('trips.status', StatusValue::Delivered)
            ->where(fn (Builder $query) => $query->whereIn('trips.driver_id', $crewIds)
                ->orWhereHas('helpers', fn (Builder $helpers) => $helpers->whereKey($crewIds)))
            ->leftJoinSub($deliveries, 'deliveries', 'deliveries.trip_id', '=', 'trips.id')
            ->select('trips.*', 'deliveries.delivered_at')
            ->withCasts(['delivered_at' => 'datetime']);
    }

    private function assignments(Request $request, string $crewId, bool $includeDriving): JsonResponse
    {
        $completed = $request->query('status') === StatusValue::Delivered->value;
        $relations = [
            'customer:id,name', 'driver:id,name', 'vehicle:id,plate',
            'helpers:id,name', 'truckerDriver:id,name', 'truckerVehicle:id,plate',
        ];

        if ($completed) {
            $crewIds = $this->historyIds($request->user(), $crewId);
            $trips = $this->completedTrips($crewIds)->with($relations)
                ->orderByDesc(DB::raw(self::TRIP_DATE))
                ->orderByDesc('trips.id')
                ->paginate($this->perPage($request))
                ->through(fn (Trip $trip) => $trip->setAttribute('assignment_role',
                    in_array($trip->driver_id, $crewIds, true) ? 'driver' : 'helper'));

            return $this->collection(AssignedTripResource::collection($trips), $trips);
        }

        $trips = Trip::query()->with($relations)
            ->where(function (Builder $query) use ($crewId, $includeDriving): void {
                $query->whereHas('helpers', fn (Builder $helpers) => $helpers->whereKey($crewId));
                if ($includeDriving) {
                    $query->orWhere('trips.driver_id', $crewId);
                }
            })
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

    /** A roster transfer must not pass a former login's history to a new user. */
    private function historyIds(User $user, string $crewId): array
    {
        $history = DB::table('crew_trip_history_members')->select('history_id')
            ->where('company_id', $user->company_id)
            ->where('driver_id', $crewId)->where('user_id', $user->id);

        $linked = Driver::query()
            ->join('crew_trip_history_members as member', 'member.driver_id', '=', 'drivers.id')
            ->whereColumn('drivers.user_id', 'member.user_id')
            ->where('member.company_id', $user->company_id)
            ->whereIn('member.history_id', $history)
            ->where('drivers.id', '!=', $crewId)
            ->pluck('drivers.id');

        return [$crewId, ...$linked];
    }
}
