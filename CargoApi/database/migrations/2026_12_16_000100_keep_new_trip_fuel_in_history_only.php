<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_fuel_entries', function (Blueprint $table): void {
            $table->string('kind', 20)->nullable();
        });

        DB::table('delivery_fuel_entries')
            ->where('paid_by_owner', false)
            ->where('amount_cents', '>', 0)
            ->whereIn('delivery_log_id', DB::table('delivery_logs')->where('fuel_cost_cents', '>', 0)->select('id'))
            ->update(['kind' => 'expense']);
    }

    public function down(): void
    {
        Schema::table('delivery_fuel_entries', function (Blueprint $table): void {
            $table->dropColumn('kind');
        });
    }
};
