<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('company_cash_flow_accounts', function (Blueprint $table): void {
            $table->bigInteger('remaining_balance_cents')->nullable();
            $table->timestamp('balance_recorded_at')->nullable();
        });

        DB::table('users')->whereIn('company_id', DB::table('company_cash_flow_accounts')->select('company_id'))
            ->where('portal_access->cash_flow_account_link', true)
            ->update(['portal_access->cash_flow_account_link' => false]);
    }

    public function down(): void
    {
        Schema::table('company_cash_flow_accounts', function (Blueprint $table): void {
            $table->dropColumn(['remaining_balance_cents', 'balance_recorded_at']);
        });
    }
};
