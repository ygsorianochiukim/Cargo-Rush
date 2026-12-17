<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('pricing_zones')->whereNotNull('transferred_to_customer_id')
            ->update(['transferred_to_customer_id' => null]);
    }

    public function down(): void
    {
        // The former exclusive assignments cannot be reconstructed from copied rates.
    }
};
