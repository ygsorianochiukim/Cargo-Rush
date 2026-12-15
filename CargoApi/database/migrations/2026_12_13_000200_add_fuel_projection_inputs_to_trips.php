<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trips', function (Blueprint $table): void {
            $table->unsignedInteger('projected_fuel_price_cents')->nullable();
            $table->decimal('projected_km_per_litre', 5, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('trips', function (Blueprint $table): void {
            $table->dropColumn(['projected_fuel_price_cents', 'projected_km_per_litre']);
        });
    }
};
