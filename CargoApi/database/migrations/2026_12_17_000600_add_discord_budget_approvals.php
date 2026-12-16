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
            $table->string('discord_budget_channel_id', 20)->nullable();
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->string('discord_budget_user_id', 20)->nullable();
            $table->unique(['company_id', 'discord_budget_user_id'], 'users_company_budget_discord_unique');
        });
        Schema::table('budget_requisitions', function (Blueprint $table): void {
            $table->string('discord_channel_id', 20)->nullable();
            $table->string('discord_message_id', 20)->nullable();
            $table->timestamp('discord_resolved_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('budget_requisitions', function (Blueprint $table): void {
            $table->dropColumn(['discord_channel_id', 'discord_message_id', 'discord_resolved_at']);
        });
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique('users_company_budget_discord_unique');
            $table->dropColumn('discord_budget_user_id');
        });
        Schema::table('assistant_settings', function (Blueprint $table): void {
            $table->dropColumn('discord_budget_channel_id');
        });
    }
};
