<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('emart_products', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->string('barcode', 64);
            $table->string('name', 120);
            $table->string('category', 40);
            $table->unsignedInteger('price_cents');
            $table->unsignedInteger('stock');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'barcode']);
        });

        Schema::table('store_credits', function (Blueprint $table): void {
            $table->uuid('emart_checkout_key')->nullable();
            $table->json('emart_receipt')->nullable();
            $table->unique(['employee_id', 'emart_checkout_key'], 'store_credits_emart_checkout_unique');
        });
    }

    public function down(): void
    {
        Schema::table('store_credits', function (Blueprint $table): void {
            $table->dropUnique('store_credits_emart_checkout_unique');
            $table->dropColumn(['emart_checkout_key', 'emart_receipt']);
        });

        Schema::dropIfExists('emart_products');
    }
};
