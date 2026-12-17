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
            // Keep the rate reference and label even when the card entry is deleted.
            $table->ulid('customer_rate_id')->nullable();
            $table->string('customer_rate_label', 160)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('trips', function (Blueprint $table): void {
            $table->dropColumn(['customer_rate_id', 'customer_rate_label']);
        });
    }
};
