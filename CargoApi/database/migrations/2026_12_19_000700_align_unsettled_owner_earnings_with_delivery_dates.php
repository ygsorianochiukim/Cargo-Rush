<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('trucker_wallet_entries as e')
            ->join('trips as t', 't.id', '=', 'e.trip_id')
            ->join('vehicles as v', 'v.id', '=', 't.vehicle_id')
            ->join('delivery_logs as d', 'd.trip_id', '=', 't.id')
            ->whereColumn('v.owner_trucker_id', 'e.trucker_id')
            ->where('e.kind', 'earning')
            ->whereNull('e.settled_by')
            ->whereNull('e.deleted_at')
            ->whereNull('d.deleted_at')
            ->whereNotNull('d.delivered_at')
            ->select(['e.id', 'e.occurred_on', 'd.delivered_at'])
            ->lazyById(500, 'e.id', 'id')
            ->each(function (object $row): void {
                $day = CarbonImmutable::parse($row->delivered_at, 'UTC')->toDateString();
                if (substr($row->occurred_on, 0, 10) !== $day) {
                    DB::table('trucker_wallet_entries')
                        ->where('id', $row->id)
                        ->whereNull('settled_by')
                        ->update(['occurred_on' => $day]);
                }
            });
    }

    public function down(): void
    {
        // The original posting dates cannot be reconstructed reliably.
    }
};
