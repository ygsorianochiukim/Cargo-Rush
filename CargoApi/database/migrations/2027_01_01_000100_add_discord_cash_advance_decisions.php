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
            $table->string('discord_cash_advance_approval_channel_id', 20)->nullable();
        });
        Schema::table('payroll_fund_requests', function (Blueprint $table): void {
            $table->string('decided_by_discord_id', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payroll_fund_requests', function (Blueprint $table): void {
            $table->dropColumn('decided_by_discord_id');
        });
        Schema::table('assistant_settings', function (Blueprint $table): void {
            $table->dropColumn('discord_cash_advance_approval_channel_id');
        });
    }
};
