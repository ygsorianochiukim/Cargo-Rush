<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pricing_zones', function (Blueprint $table): void {
            $table->foreignUlid('truck_category_id')->nullable()->constrained('truck_categories');
            $table->index(['company_id', 'truck_category_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('pricing_zones', function (Blueprint $table): void {
            $table->dropIndex(['company_id', 'truck_category_id', 'status']);
            $table->dropConstrainedForeignId('truck_category_id');
        });
    }
};
