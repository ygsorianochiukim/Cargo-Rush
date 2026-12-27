<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_fund_requests', function (Blueprint $table): void {
            $table->string('discord_channel_id', 20)->nullable();
            $table->string('discord_message_id', 20)->nullable();
            $table->timestamp('discord_resolved_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payroll_fund_requests', function (Blueprint $table): void {
            $table->dropColumn(['discord_channel_id', 'discord_message_id', 'discord_resolved_at']);
        });
    }
};
