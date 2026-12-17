<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_cash_flow_movements', function (Blueprint $table): void {
            $table->bigInteger('company_fund_after_cents')->nullable();
            $table->bigInteger('settled_amount_cents')->nullable();
            $table->index(['company_id', 'created_at', 'id'], 'company_cash_flow_history_order');
        });
    }

    public function down(): void
    {
        Schema::table('company_cash_flow_movements', function (Blueprint $table): void {
            $table->dropIndex('company_cash_flow_history_order');
            $table->dropColumn(['company_fund_after_cents', 'settled_amount_cents']);
        });
    }
};
