<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shareholder_resolutions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('sequence');
            $table->string('kind', 32);
            $table->string('status', 16);
            $table->string('title', 150);
            $table->json('payload');
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('discord_message_id', 20)->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'year', 'sequence']);
            $table->index(['company_id', 'status', 'discord_message_id', 'id'], 'shareholder_resolutions_discord');
        });

        Schema::table('assistant_settings', function (Blueprint $table): void {
            $table->string('discord_shareholders_channel_id', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('assistant_settings', function (Blueprint $table): void {
            $table->dropColumn('discord_shareholders_channel_id');
        });
        Schema::dropIfExists('shareholder_resolutions');
    }
};
