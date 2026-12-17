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
            $table->boolean('is_draft')->default(false);
            $table->ulid('copied_from_rate_id')->nullable();
            $table->unique(['customer_id', 'copied_from_rate_id'], 'customer_rates_unique_copy');
        });
    }

    public function down(): void
    {
        Schema::table('customer_rates', function (Blueprint $table): void {
            $table->dropUnique('customer_rates_unique_copy');
            $table->dropColumn(['is_draft', 'copied_from_rate_id']);
        });
    }
};
