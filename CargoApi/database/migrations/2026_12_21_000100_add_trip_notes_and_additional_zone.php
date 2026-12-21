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
            $table->text('notes')->nullable();
            $table->foreignUlid('additional_zone_id')->nullable()->constrained('pricing_zones');
            $table->unsignedBigInteger('additional_zone_cents')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('trips', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('additional_zone_id');
            $table->dropColumn(['notes', 'additional_zone_cents']);
        });
    }
};
