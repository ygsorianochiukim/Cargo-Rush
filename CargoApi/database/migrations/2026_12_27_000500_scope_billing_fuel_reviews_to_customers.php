<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_fuel_reviews', function (Blueprint $table): void {
            $table->foreignUlid('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->index(['company_id', 'customer_id', 'cutoff_start'], 'fuel_reviews_customer_cutoff');
        });
    }

    public function down(): void
    {
        Schema::table('billing_fuel_reviews', function (Blueprint $table): void {
            $table->dropIndex('fuel_reviews_customer_cutoff');
            $table->dropConstrainedForeignId('customer_id');
        });
    }
};
