<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('truck_sizes', function (Blueprint $table): void {
            $table->unsignedInteger('quotation_per_km_cents')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('truck_sizes', function (Blueprint $table): void {
            $table->dropColumn('quotation_per_km_cents');
        });
    }
};
