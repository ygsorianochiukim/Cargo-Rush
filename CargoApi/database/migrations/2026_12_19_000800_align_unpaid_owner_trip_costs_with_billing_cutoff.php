<?php

declare(strict_types=1);

use App\Domain\Delivery\Models\DeliveryLog;
use App\Domain\Finance\Models\LedgerEntry;
use App\Domain\Finance\Services\FinanceService;
use App\Domain\Finance\Services\OwnerPayablesService;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trucker\Models\WalletEntry;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $calendar = app(OwnerPayablesService::class)->calendar();
        $entries = DB::table('trucker_wallet_entries as e')
            ->join('trips as t', 't.id', '=', 'e.trip_id')
            ->join('vehicles as v', 'v.id', '=', 't.vehicle_id')
            ->join('delivery_logs as d', 'd.trip_id', '=', 't.id')
            ->whereColumn('v.owner_trucker_id', 'e.trucker_id')
            ->where('e.kind', 'earning')->whereNull('e.settled_by')
            ->whereNull('e.deleted_at')->whereNull('d.deleted_at')
            ->whereNotNull('d.posted_truck_id')
            ->whereColumn('d.posted_on', '<>', 'e.occurred_on')
            ->select(['e.id', 'e.company_id', 'd.id as log_id']);

        foreach ($entries->lazyById(200, 'e.id', 'id') as $row) {
            app(Tenant::class)->use($row->company_id, fn () => DB::transaction(function () use ($row, $calendar): void {
                $entry = WalletEntry::whereNull('settled_by')->lockForUpdate()->find($row->id);
                $log = DeliveryLog::lockForUpdate()->find($row->log_id);
                if (! $entry || ! $log?->posted_on || ! $log->delivered_at?->isSameDay($entry->occurred_on)) {
                    return;
                }

                $from = $log->posted_on;
                $to = $entry->occurred_on;
                $period = $calendar->between($from, $from)[0];
                if ($to->betweenIncluded($period->start, $period->end)) {
                    return;
                }
                // Never reopen a cutoff already covered by a settlement.
                foreach ([$from, $to] as $day) {
                    if (WalletEntry::where('trucker_id', $entry->trucker_id)
                        ->whereIn('kind', ['payout', 'adjustment'])
                        ->whereDate('period_start', '<=', $day)->whereDate('period_end', '>=', $day)->exists()) {
                        return;
                    }
                }

                $truck = $log->posted_truck_id;
                $amounts = [
                    'fuel_cents' => (int) $log->posted_fuel_cents,
                    'allowance_cents' => $log->posted_allowance_cents + $log->posted_driver_allowance_cents + $log->posted_helper_allowance_cents,
                    'driver_salary_cents' => (int) $log->posted_driver_salary_cents,
                    'helper_salary_cents' => (int) $log->posted_helper_salary_cents,
                ];
                $source = LedgerEntry::where('truck_id', $truck)->whereDate('date', $from)->lockForUpdate()->firstOrFail();
                foreach ($amounts as $field => $amount) {
                    if ($source->$field < $amount) {
                        throw new RuntimeException("Insufficient posted {$field} for delivery {$log->id}");
                    }
                }
                $finance = app(FinanceService::class);
                $values = array_values($amounts);
                $finance->chargeTripCosts($truck, $from, ...array_map(fn (int $amount) => -$amount, $values));
                $finance->chargeTripCosts($truck, $to, ...$values);
                $log->forceFill(['posted_on' => $to->toDateString()])->saveQuietly();
            }));
        }
    }

    public function down(): void
    {
        // Do not move costs back into a different billing period.
    }
};
