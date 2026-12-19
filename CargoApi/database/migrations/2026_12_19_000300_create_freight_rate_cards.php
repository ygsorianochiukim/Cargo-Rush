<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('freight_rates', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->string('service', 24);
            $table->string('origin', 100);
            $table->string('destination', 100);
            $table->unsignedInteger('included_milli')->nullable();
            $table->unsignedInteger('base_cents')->nullable();
            $table->unsignedInteger('excess_cents')->nullable();
            $table->string('lead_time', 100)->nullable();
            $table->boolean('listed')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'service', 'origin', 'destination'], 'freight_rates_company_lane_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('freight_rates');
    }
};
