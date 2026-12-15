<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_logs', function (Blueprint $table): void {
            $table->boolean('fuel_paid_by_owner')->default(false);
        });

        Schema::create('delivery_fuel_entries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('delivery_log_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('payment_source_id')->nullable()->constrained()->nullOnDelete();
            $table->date('filled_on');
            $table->decimal('litres', 10, 2)->nullable();
            $table->unsignedBigInteger('amount_cents')->nullable();
            $table->boolean('paid_by_owner')->default(false);
            $table->string('note')->nullable();
            $table->timestamps();
            $table->index(['delivery_log_id', 'filled_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_fuel_entries');

        Schema::table('delivery_logs', function (Blueprint $table): void {
            $table->dropColumn('fuel_paid_by_owner');
        });
    }
};
