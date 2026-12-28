<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_rate_cards', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('customer_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->unique(['customer_id', 'name']);
            $table->timestamps();
        });
        Schema::table('customer_rates', function (Blueprint $table): void {
            $table->foreignUlid('rate_card_id')->nullable()->constrained('customer_rate_cards')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('customer_rates', fn (Blueprint $table) => $table->dropConstrainedForeignId('rate_card_id'));
        Schema::dropIfExists('customer_rate_cards');
    }
};
