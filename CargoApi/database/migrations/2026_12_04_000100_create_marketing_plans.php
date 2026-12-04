<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_profiles', function (Blueprint $table): void {
            $table->string('discord_channel_id', 20)->nullable();
        });

        Schema::create('marketing_plans', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->string('brief', 500)->nullable();
            $table->json('brand');
            $table->string('discord_channel_id', 20);
            $table->string('status', 20)->default('queued');
            $table->string('discord_status', 20)->default('pending');
            $table->json('approved_ids')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'created_at']);
        });

        Schema::table('marketing_drafts', function (Blueprint $table): void {
            $table->foreignUlid('marketing_plan_id')->nullable()->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('plan_day')->nullable();
            $table->unique(['marketing_plan_id', 'plan_day']);
        });
    }

    public function down(): void
    {
        Schema::table('marketing_drafts', function (Blueprint $table): void {
            $table->dropUnique(['marketing_plan_id', 'plan_day']);
            $table->dropConstrainedForeignId('marketing_plan_id');
            $table->dropColumn('plan_day');
        });
        Schema::dropIfExists('marketing_plans');
        Schema::table('marketing_profiles', fn (Blueprint $table) => $table->dropColumn('discord_channel_id'));
    }
};
