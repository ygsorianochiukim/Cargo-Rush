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
            $table->json('quotation_distance_tier')->nullable();
            $table->json('quotation_weight_tier')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('truck_sizes', function (Blueprint $table): void {
            $table->dropColumn(['quotation_distance_tier', 'quotation_weight_tier']);
        });
    }
};
