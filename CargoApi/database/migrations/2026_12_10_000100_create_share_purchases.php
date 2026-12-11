<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->json('share_offer')->nullable();
        });

        Schema::create('share_purchases', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained();
            $table->foreignId('buyer_id')->constrained('users');
            $table->string('buyer_name');
            $table->string('company_name');
            $table->uuid('request_key');
            $table->unsignedBigInteger('shares');
            $table->unsignedBigInteger('unit_price_cents');
            $table->string('status', 16)->default('pending');
            $table->string('payment_reference', 100)->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'buyer_id', 'request_key']);
            $table->unique(['company_id', 'payment_reference']);
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('share_purchases');
        Schema::table('companies', function (Blueprint $table): void {
            $table->dropColumn('share_offer');
        });
    }
};
