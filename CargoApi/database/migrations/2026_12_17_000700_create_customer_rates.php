<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_rates', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('customer_id')->constrained()->cascadeOnDelete();
            $table->string('label', 160);
            $table->unsignedInteger('amount_cents');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'customer_id', 'label']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_rates');
    }
};
