<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_rates', function (Blueprint $table): void {
            $table->ulid('source_bracket_id')->nullable();
            $table->json('zone_rate')->nullable();
            $table->unique(['customer_id', 'source_bracket_id']);
        });
    }

    public function down(): void
    {
        Schema::table('customer_rates', function (Blueprint $table): void {
            $table->dropUnique(['customer_id', 'source_bracket_id']);
            $table->dropColumn(['source_bracket_id', 'zone_rate']);
        });
    }
};
