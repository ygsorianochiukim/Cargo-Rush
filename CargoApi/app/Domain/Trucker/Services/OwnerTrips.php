<?php

declare(strict_types=1);

namespace App\Domain\Trucker\Services;

use App\Domain\Delivery\Models\DeliveryLog;
use App\Domain\Payroll\Support\PayPeriod;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Enums\WalletEntryKind;
use App\Domain\Trip\Models\Trip;
use App\Domain\Trucker\Models\Trucker;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class OwnerTrips
{
    public const TIMEZONE = Trip::REFERENCE_TIMEZONE;

    public const REMINDER_MINUTES = 60;

    /** @return Builder<Trip> */
    public function forOwner(Trucker $owner): Builder
    {
        return $this->whereOwner(Trip::query(), $owner);
    }

    private function whereOwner(Builder $query, Trucker $owner, bool $includeArchivedTrucks = false): Builder
    {
        return $query->where(function (Builder $trips) use ($owner, $includeArchivedTrucks): void {
            $trips->where('trucker_id', $owner->getKey())
                ->orWhere(fn (Builder $fleet) => $fleet->whereNull('trucker_id')
                    ->whereHas('vehicle', fn (Builder $vehicle) => $vehicle
                        ->when($includeArchivedTrucks, fn (Builder $query) => $query->withTrashed())
                        ->where('owner_trucker_id', $owner->getKey())));
        });
    }

    /** @return Builder<Trip> */
    public function completedIn(Trucker $owner, PayPeriod $period): Builder
    {
        $startDate = $period->start->toDateString();
        $endDate = $period->end->toDateString();
        $first = Carbon::parse($startDate, self::TIMEZONE)->utc();
        $next = Carbon::parse($endDate, self::TIMEZONE)->addDay()->utc();
        $posted = fn (Builder $entry) => $entry->whereIn('kind', [WalletEntryKind::Earning, WalletEntryKind::Commission]);
        $delivered = fn (Builder $log) => $log->whereNotNull('delivered_at');

        return Trip::query()->where('status', StatusValue::Delivered)
            ->where(function (Builder $dates) use ($owner, $posted, $delivered, $startDate, $endDate, $first, $next): void {
                // A posted run follows the payee and billing date captured at completion.
                $dates->whereHas('walletEntries', fn (Builder $entry) => $posted($entry)
                    ->where('trucker_id', $owner->id)->whereDate('occurred_on', '>=', $startDate)->whereDate('occurred_on', '<=', $endDate));
                $dates->orWhere(function (Builder $unposted) use ($owner, $posted, $delivered, $first, $next): void {
                    $this->whereOwner($unposted, $owner, includeArchivedTrucks: true)
                        ->whereDoesntHave('walletEntries', $posted)
                        ->where(fn (Builder $day) => $day
                            ->whereHas('deliveryLog', fn (Builder $log) => $log->where('delivered_at', '>=', $first)->where('delivered_at', '<', $next))
                            ->orWhere(fn (Builder $fallback) => $fallback->whereDoesntHave('deliveryLog', $delivered)
                                ->whereRaw('COALESCE(scheduled_at, created_at) >= ? AND COALESCE(scheduled_at, created_at) < ?', [$first, $next])));
                });
            })
            ->orderByDesc(DeliveryLog::query()->select('delivered_at')->whereColumn('trip_id', 'trips.id')->limit(1))
            ->orderByDesc('scheduled_at')->orderByDesc('id');
    }

    /** @param Builder<Trip> $trips @return Builder<Trip> */
    public function scheduled(Builder $trips): Builder
    {
        return $trips->whereIn('status', [StatusValue::Scheduled, StatusValue::Assigned, StatusValue::Pending])
            ->whereNotNull('scheduled_at');
    }

    /** @param Builder<Trip> $trips @return Builder<Trip> */
    public function withTrucks(Builder $trips): Builder
    {
        return $trips->with([
            'vehicle' => fn ($vehicle) => $vehicle->withTrashed()->select(['id', 'plate']),
            'truckerVehicle' => fn ($vehicle) => $vehicle->withTrashed()->select(['id', 'trucker_id', 'plate']),
        ]);
    }

    public function plate(Trip $trip): ?string
    {
        if ($trip->trucker_id === null) {
            return $trip->vehicle?->plate;
        }

        return $trip->truckerVehicle?->trucker_id === $trip->trucker_id ? $trip->truckerVehicle->plate : null;
    }

    public function row(Trip $trip, Carbon $now): array
    {
        return [
            'id' => $trip->id,
            'reference' => $trip->reference,
            'origin' => $trip->origin,
            'destination' => $trip->destination,
            'plate' => $this->plate($trip),
            'status' => $trip->status->value,
            'scheduled_at' => $trip->scheduled_at?->toISOString(),
            'delivered_at' => $trip->deliveryLog?->delivered_at?->toISOString(),
            'reminder_due' => in_array($trip->status, [StatusValue::Scheduled, StatusValue::Assigned, StatusValue::Pending], true)
                && $trip->scheduled_at?->gt($now) && $trip->scheduled_at->lte($now->copy()->addMinutes(self::REMINDER_MINUTES)),
        ];
    }
}
