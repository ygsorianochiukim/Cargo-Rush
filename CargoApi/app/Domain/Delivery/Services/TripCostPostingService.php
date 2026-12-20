<?php

declare(strict_types=1);

namespace App\Domain\Delivery\Services;

use App\Domain\Delivery\Models\DeliveryLog;
use App\Domain\Finance\Models\Expense;
use App\Domain\Finance\Models\ExpenseCategory;
use App\Domain\Finance\Services\FinanceService;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Trip\Models\Trip;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class TripCostPostingService
{
    public function __construct(private readonly FinanceService $finance) {}

    public function syncTrip(Trip $trip): void
    {
        $log = DeliveryLog::query()->where('trip_id', $trip->id)->first();

        if ($log !== null) {
            $this->sync($log);
        }
    }

    public function updateToll(DeliveryLog $delivery, array $data): DeliveryLog
    {
        return DB::transaction(function () use ($delivery, $data): DeliveryLog {
            $trip = $delivery->trip()->lockForUpdate()->firstOrFail();
            $log = $trip->deliveryLog()->lockForUpdate()->findOrFail($delivery->id);
            abort_unless($trip->status === StatusValue::Delivered && $log->status === StatusValue::Delivered, 422, 'Update the toll after delivery.');

            $amount = (int) $data['toll_cents'];
            $trip->toll_cents = $amount ?: null;
            if (array_key_exists('toll_receipt_no', $data)) {
                $trip->toll_receipt_no = $amount ? $data['toll_receipt_no'] : null;
            }
            $trip->save();

            $expense = $log->posted_toll_expense_id
                ? Expense::where('trip_id', $trip->id)->lockForUpdate()->find($log->posted_toll_expense_id)
                : null;
            if (! $amount || ! $this->postable($log, $trip)) {
                $expense?->delete();
                $log->posted_toll_expense_id = null;
            } elseif ($expense) {
                $expense->update(['amount_cents' => $amount, 'reference' => $trip->toll_receipt_no ?? $trip->reference]);
            } else {
                $truck = $this->finance->truckForVehicle($trip->vehicle_id, $trip->vehicle?->plate);
                $log->posted_toll_expense_id = $this->chargeToll($trip, $truck->getKey(), $log->delivered_at, $amount)->getKey();
            }
            $log->saveQuietly();

            return $log->setRelation('trip', $trip);
        });
    }

    public function syncCrewSalaries(Trip $trip): void
    {
        DB::transaction(function () use ($trip): void {
            $log = DeliveryLog::query()->where('trip_id', $trip->id)->lockForUpdate()->first();
            if ($log === null || ! $this->postable($log, $trip)) {
                return;
            }

            $driver = (int) $trip->driver_salary_cents;
            $helpers = (int) $trip->helper_salary_cents;
            $driverDelta = $driver - (int) $log->posted_driver_salary_cents;
            $helperDelta = $helpers - (int) $log->posted_helper_salary_cents;
            if ($driverDelta === 0 && $helperDelta === 0) {
                return;
            }

            $truckId = $log->posted_truck_id ?? $this->finance->truckForVehicle($trip->vehicle_id, $trip->vehicle?->plate)->getKey();
            $on = $log->posted_on ?? $log->delivered_at->copy()->startOfDay();
            $this->finance->chargeTripCosts($truckId, $on, 0, 0, $driverDelta, $helperDelta);
            $log->forceFill([
                'posted_driver_salary_cents' => $driver,
                'posted_helper_salary_cents' => $helpers,
                'posted_truck_id' => $truckId,
                'posted_on' => $on->toDateString(),
            ])->saveQuietly();
        });
    }

    public function sync(DeliveryLog $log): DeliveryLog
    {
        return DB::transaction(function () use ($log): DeliveryLog {
            $log = DeliveryLog::withTrashed()->lockForUpdate()->findOrFail($log->getKey());
            $this->takeOff($log);

            $trip = Trip::withTrashed()->find($log->trip_id);

            if (! $this->postable($log, $trip)) {
                return $log;
            }

            $fuel = (int) $log->fuel_cost_cents;
            $driverAllowance = (int) $trip->driver_allowance_cents;
            $helperAllowance = (int) $trip->helper_allowance_cents;
            $allowance = (int) $trip->allowance_cents;
            $driverSalary = (int) $trip->driver_salary_cents;
            $helperSalary = (int) $trip->helper_salary_cents;
            $toll = (int) $trip->toll_cents;

            $totalAllowance = $driverAllowance + $helperAllowance + $allowance;

            if ($fuel + $totalAllowance + $driverSalary + $helperSalary + $toll === 0) {
                return $log;
            }

            $truck = $this->finance->truckForVehicle($trip->vehicle_id, $trip->vehicle?->plate);
            $on = $log->delivered_at->copy()->startOfDay();

            $this->finance->chargeTripCosts($truck->getKey(), $on, $fuel, $totalAllowance, $driverSalary, $helperSalary);

            $log->forceFill([
                'posted_fuel_cents' => $fuel,
                'posted_driver_allowance_cents' => $driverAllowance,
                'posted_helper_allowance_cents' => $helperAllowance,
                ...array_filter([
                    'posted_allowance_cents' => $allowance,
                    'posted_driver_salary_cents' => $driverSalary,
                    'posted_helper_salary_cents' => $helperSalary,
                ]),
                ...($toll > 0 ? ['posted_toll_expense_id' => $this->chargeToll($trip, $truck->getKey(), $on, $toll)->getKey()] : []),
                'posted_truck_id' => $truck->getKey(),
                'posted_on' => $on->toDateString(),
            ])->saveQuietly();

            return $log;
        });
    }

    public function takeOff(DeliveryLog $log): void
    {
        if ($log->posted_truck_id !== null && $log->posted_on !== null) {
            $this->finance->chargeTripCosts(
                $log->posted_truck_id,
                $log->posted_on,
                -(int) $log->posted_fuel_cents,
                -((int) $log->posted_driver_allowance_cents + (int) $log->posted_helper_allowance_cents + (int) $log->posted_allowance_cents),
                -(int) $log->posted_driver_salary_cents,
                -(int) $log->posted_helper_salary_cents,
            );
        }

        if ($log->posted_toll_expense_id !== null) {
            Expense::query()->find($log->posted_toll_expense_id)?->delete();
        }

        $log->forceFill([
            'posted_fuel_cents' => 0,
            'posted_driver_allowance_cents' => 0,
            'posted_helper_allowance_cents' => 0,
            ...array_map(static fn () => 0, array_filter([
                'posted_allowance_cents' => $log->posted_allowance_cents,
                'posted_driver_salary_cents' => $log->posted_driver_salary_cents,
                'posted_helper_salary_cents' => $log->posted_helper_salary_cents,
            ])),
            ...($log->posted_toll_expense_id !== null ? ['posted_toll_expense_id' => null] : []),
            'posted_truck_id' => null,
            'posted_on' => null,
        ])->saveQuietly();
    }

    private function chargeToll(Trip $trip, string $truckId, CarbonInterface $on, int $toll): Expense
    {
        $category = ExpenseCategory::firstOrCreate(['key' => 'toll-parking'], [
            'name' => 'Toll & Parking',
            'description' => 'Toll gates, terminal fees and parking.',
            'icon' => 'route',
            'position' => 30,
        ]);

        return Expense::create([
            'category_id' => $category->getKey(),
            'truck_id' => $truckId,
            'trip_id' => $trip->getKey(),
            'vehicle_id' => $trip->vehicle_id,
            'driver_id' => $trip->driver_id,
            'ledger_entry_id' => $this->finance->openDailyRowForTruck($truckId, $on)->getKey(),
            'date' => $on->toDateString(),
            'amount_cents' => $toll,
            'currency' => 'PHP',
            'reference' => $trip->toll_receipt_no ?? $trip->reference,
            'note' => sprintf('Toll for trip %s', $trip->reference),
            'status' => StatusValue::Active->value,
        ]);
    }

    private function postable(DeliveryLog $log, ?Trip $trip): bool
    {
        return $trip !== null
            && ! $trip->trashed()
            && ! $log->trashed()
            && $log->status === StatusValue::Delivered
            && $log->delivered_at !== null
            && $trip->vehicle_id !== null
            && ! $trip->hauledByPartner();
    }
}
