<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_cash_flow_accounts', function (Blueprint $table): void {
            $table->bigInteger('cash_on_hand_cents')->nullable();
            $table->bigInteger('checking_balance_cents')->nullable();
            $table->bigInteger('savings_balance_cents')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('company_cash_flow_accounts', function (Blueprint $table): void {
            $table->dropColumn(['cash_on_hand_cents', 'checking_balance_cents', 'savings_balance_cents']);
        });
    }
};
