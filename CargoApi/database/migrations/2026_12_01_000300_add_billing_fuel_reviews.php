<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_settings', function (Blueprint $table): void {
            $table->string('discord_billing_channel_id', 20)->nullable();
            $table->string('discord_billing_guild_id', 20)->nullable();
        });
        Schema::create('billing_fuel_reviews', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->date('cutoff_start');
            $table->string('attachment_id', 20);
            $table->string('discord_user_id', 20);
            $table->string('filename');
            $table->json('rows');
            $table->string('status', 16)->default('pending');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'attachment_id']);
            $table->index(['company_id', 'cutoff_start', 'status']);
        });
        Schema::create('billing_fuel_changes', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('review_id')->constrained('billing_fuel_reviews')->cascadeOnDelete();
            $table->ulid('invoice_id');
            $table->string('invoice_number');
            $table->string('trip_reference');
            $table->date('trip_date');
            $table->string('market', 6);
            $table->unsignedInteger('diesel_cents');
            $table->unsignedBigInteger('previous_trip_price_cents');
            $table->unsignedBigInteger('new_trip_price_cents');
            $table->unsignedBigInteger('previous_invoice_cents');
            $table->unsignedBigInteger('new_invoice_cents');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_fuel_changes');
        Schema::dropIfExists('billing_fuel_reviews');
        Schema::table('assistant_settings', fn (Blueprint $table) => $table->dropColumn(['discord_billing_channel_id', 'discord_billing_guild_id']));
    }
};
