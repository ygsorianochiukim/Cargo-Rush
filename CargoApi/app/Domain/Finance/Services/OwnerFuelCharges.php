<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Delivery\Models\DeliveryFuelEntry;
use App\Domain\Delivery\Models\DeliveryLog;
use App\Domain\Finance\Models\LedgerEntry;
use App\Domain\Finance\Models\Truck;
use App\Domain\Fuel\Models\FuelRecord;
use App\Domain\Shared\Enums\StatusValue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class OwnerFuelCharges
{
    private function history(array $vehicleIds): Builder
    {
        return DeliveryFuelEntry::query()
            ->where(fn ($q) => $q->whereNull('kind')->orWhere('kind', DeliveryFuelEntry::LEGACY_INPUT))
            ->where(fn ($q) => $q->where('amount_cents', '>', 0)
                ->orWhere(fn ($q) => $q->where('paid_by_owner', true)->whereNotNull('receipt_no')))
            ->whereHas('deliveryLog', fn ($log) => $log->where('status', StatusValue::Delivered->value)
                ->whereHas('trip', fn ($trip) => $trip->whereIn('vehicle_id', $vehicleIds)->whereNull('trucker_id')
                    ->where('status', StatusValue::Delivered->value)));
    }

    private function fills(array $vehicleIds): Builder
    {
        return FuelRecord::query()->whereIn('vehicle_id', $vehicleIds)
            ->where('status', StatusValue::Active->value)->where('amount_cents', '>', 0);
    }

    public function earliest(array $vehicleIds): ?string
    {
        $dates = array_filter([
            LedgerEntry::query()->whereIn('truck_id', Truck::query()->select('id')->whereIn('vehicle_id', $vehicleIds))
                ->where('fuel_cents', '>', 0)->min('date'),
            $this->fills($vehicleIds)->where('paid_by_owner', false)->whereNull('posted_on')->min('logged_at'),
            $this->history($vehicleIds)->where('paid_by_owner', false)->min('filled_on'),
        ]);

        return $dates === [] ? null : substr((string) min($dates), 0, 10);
    }

    /** @return Collection<int, array<string, mixed>> */
    public function charges(
        Collection $plates,
        Collection $vehicleByTruck,
        Collection $ledger,
        string $start,
        string $end,
        array $settledDays,
        bool $legacySettlement,
    ): Collection {
        $vehicleIds = $plates->keys()->all();
        $fills = $this->fills($vehicleIds)
            ->where(function ($query) use ($start, $end, $legacySettlement): void {
                $query->whereDate('posted_on', '>=', $start)->whereDate('posted_on', '<=', $end);
                if (! $legacySettlement) {
                    $query->orWhere(fn ($q) => $q->whereNull('posted_on')
                        ->whereBetween('logged_at', [$start.' 00:00:00', $end.' 23:59:59']));
                }
            })
            ->with(['driver:id,name', 'paymentSource:id,name,last_four'])
            ->orderBy('logged_at')->orderBy('id')->get();

        $charges = collect();
        $posted = [];
        $ownerReceipts = [];
        foreach ($fills as $fill) {
            $on = ($fill->posted_on ?? $fill->logged_at)->toDateString();
            if (isset($settledDays[$on])) {
                continue;
            }

            $vehicle = $fill->vehicle_id;
            if ($fill->paid_by_owner) {
                $ownerReceipts[$vehicle.'|'.$on.'|'.strtoupper(trim($fill->receipt_no))] = true;

                continue;
            }
            $cents = $fill->isPosted() ? (int) $fill->posted_cents : (int) $fill->amount_cents;
            $key = $vehicle.'|'.$on;
            if ($fill->isPosted()) {
                $posted[$key] = ($posted[$key] ?? 0) + $cents;
            }
            $charges->push([
                'kind' => OwnerPayablesService::FUEL, 'source' => 'fill',
                'on' => $on, 'vehicle_id' => $vehicle, 'plate' => $plates[$vehicle],
                'label' => $fill->receipt_no === null ? 'Fuel fill' : "Fill · {$fill->receipt_no}",
                'receipt_no' => $fill->receipt_no, 'detail' => $fill->driver?->name,
                'litres' => $fill->litres, 'paid_with' => $fill->paymentSource?->label(), 'cents' => $cents,
            ]);
        }

        // Older trip expenses and posted fills are already in the daily ledger.
        $logs = DeliveryLog::query()->whereIn('posted_truck_id', $vehicleByTruck->keys())
            ->whereDate('posted_on', '>=', $start)->whereDate('posted_on', '<=', $end)->where('posted_fuel_cents', '>', 0)
            ->with([
                'trip' => fn ($q) => $q->withTrashed()->select(['id', 'reference', 'origin', 'destination']),
                'paymentSource:id,name,last_four',
                'fuelEntries' => fn ($q) => $q->where('kind', DeliveryFuelEntry::EXPENSE),
            ])->get();
        foreach ($logs as $log) {
            $on = $log->posted_on->toDateString();
            if (isset($settledDays[$on])) {
                continue;
            }
            $vehicle = $vehicleByTruck[$log->posted_truck_id];
            $key = $vehicle.'|'.$on;
            $posted[$key] = ($posted[$key] ?? 0) + $log->posted_fuel_cents;
            // On mixed logs the flag describes any owner-paid entry, not the posted company expense.
            if ($log->fuel_paid_by_owner && $log->fuelEntries->isEmpty()) {
                continue;
            }
            $litres = $log->fuelEntries->whereNotNull('litres');
            $charges->push([
                'kind' => OwnerPayablesService::FUEL, 'source' => 'run',
                'on' => $on, 'vehicle_id' => $vehicle, 'plate' => $plates[$vehicle],
                'label' => $log->trip?->reference === null ? 'Fuel on a run' : "Run {$log->trip->reference}",
                'trip_id' => $log->trip_id, 'receipt_no' => null,
                'detail' => $log->trip === null ? null : "{$log->trip->origin} → {$log->trip->destination}",
                'litres' => $log->fuelEntries->isEmpty() ? $log->fuel_litres : ($litres->isEmpty() ? null : (float) $litres->sum('litres')),
                'paid_with' => $log->paymentSource?->label(), 'cents' => (int) $log->posted_fuel_cents,
            ]);
        }

        foreach ($ledger as $row) {
            $vehicle = $vehicleByTruck[$row->truck_id];
            $on = $row->date->toDateString();
            $key = $vehicle.'|'.$on;
            $covered = min($posted[$key] ?? 0, (int) $row->fuel_cents);
            $posted[$key] = ($posted[$key] ?? 0) - $covered;
            if ($row->fuel_cents > $covered) {
                $charges->push([
                    'kind' => OwnerPayablesService::FUEL, 'source' => 'ledger',
                    'on' => $on, 'vehicle_id' => $vehicle, 'plate' => $plates[$vehicle],
                    'label' => 'Fuel entered on the truck sheet', 'receipt_no' => null,
                    'detail' => null, 'litres' => null, 'paid_with' => null, 'cents' => $row->fuel_cents - $covered,
                ]);
            }
        }

        if (! $legacySettlement) {
            $this->includeDeliveryHistory($charges, $plates, $start, $end, $settledDays, $ownerReceipts);
        }

        return $charges->sortBy([['on', 'asc'], ['plate', 'asc'], ['receipt_no', 'asc']])->values();
    }

    private function includeDeliveryHistory(Collection $charges, Collection $plates, string $start, string $end, array $settledDays, array $ownerReceipts): void
    {
        $receipts = [];
        foreach ($charges as $index => $charge) {
            if ($charge['source'] === 'fill') {
                $receipts[$charge['vehicle_id']][] = $index;
            }
        }

        $entries = $this->history($plates->keys()->all())->whereDate('filled_on', '>=', $start)->whereDate('filled_on', '<=', $end)
            ->with(['deliveryLog.trip:id,vehicle_id,reference,origin,destination', 'paymentSource:id,name,last_four'])
            ->orderByDesc('paid_by_owner')
            ->orderByRaw('CASE WHEN receipt_no IS NULL THEN 1 ELSE 0 END')->orderBy('id')->get();
        foreach ($entries as $entry) {
            $trip = $entry->deliveryLog->trip;
            $on = $entry->filled_on->toDateString();
            if (isset($settledDays[$on])) {
                continue;
            }

            $key = $trip->vehicle_id.'|'.$on;
            $review = null;
            if (filled($entry->receipt_no)) {
                $receipt = $key.'|'.strtoupper(trim($entry->receipt_no));
                if (isset($ownerReceipts[$receipt])) {
                    continue;
                }
                if ($entry->paid_by_owner) {
                    $ownerReceipts[$receipt] = true;
                }
            }
            // A fill can explain one delivery entry. Matching by amount alone across dates
            // risks silently dropping separate purchases at the same pump price.
            foreach ($receipts[$trip->vehicle_id] ?? [] as $position => $index) {
                $fill = $charges[$index];
                $sameDay = $on === $fill['on'];
                $sameAmount = $entry->amount_cents === $fill['cents'];
                $sameLitres = $entry->litres !== null && $entry->litres === $fill['litres'];
                if (filled($entry->receipt_no)) {
                    $matches = ($sameDay || $sameAmount)
                        && strcasecmp(trim($entry->receipt_no), trim((string) $fill['receipt_no'])) === 0;
                } else {
                    $matches = ! $entry->paid_by_owner && $sameDay && $sameAmount && ($entry->litres === null || $sameLitres);
                    if (! $sameDay && $sameAmount && $sameLitres) {
                        $review = "Check for a duplicate with the {$fill['on']} fuel expense (receipt {$fill['receipt_no']}).";
                    }
                }
                if (! $matches) {
                    continue;
                }
                unset($receipts[$trip->vehicle_id][$position]);
                if ($entry->paid_by_owner) {
                    $charges->forget($index);
                } else {
                    $charges[$index] = [...$fill, 'trip_id' => $trip->id];
                }

                continue 2;
            }
            if ($entry->paid_by_owner) {
                continue;
            }
            $charges->push([
                'kind' => OwnerPayablesService::FUEL, 'source' => 'run',
                'on' => $on, 'vehicle_id' => $trip->vehicle_id, 'plate' => $plates[$trip->vehicle_id],
                'label' => "Run {$trip->reference}", 'trip_id' => $trip->id, 'receipt_no' => $entry->receipt_no,
                'detail' => $review ?? "{$trip->origin} → {$trip->destination}", 'litres' => $entry->litres,
                'paid_with' => $entry->paymentSource?->label(), 'cents' => $entry->amount_cents,
            ]);
        }
    }
}
