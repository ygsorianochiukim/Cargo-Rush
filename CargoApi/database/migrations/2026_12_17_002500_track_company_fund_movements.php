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
            $table->dropForeign(['payment_source_id']);
            $table->ulid('payment_source_id')->nullable()->change();
            $table->foreign('payment_source_id')->references('id')->on('payment_sources')->nullOnDelete();
            $table->unsignedBigInteger('fund_version')->default(0);
        });

        DB::table('company_cash_flow_accounts')->whereNull('savings_balance_cents')
            ->whereNotNull('remaining_balance_cents')->update(['savings_balance_cents' => DB::raw('remaining_balance_cents')]);

        Schema::create('company_cash_flow_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 32);
            $table->string('reference', 36);
            $table->bigInteger('savings_balance_cents')->default(0);
            $table->bigInteger('checking_balance_cents')->default(0);
            $table->bigInteger('cash_on_hand_cents')->default(0);
            $table->timestamp('created_at');
            $table->unique(['company_id', 'kind', 'reference'], 'company_cash_flow_movement_event');
        });
    }

    public function down(): void
    {
        if (DB::table('company_cash_flow_accounts')->whereNull('payment_source_id')->exists()) {
            throw new RuntimeException('Cash Flow fund balances exist without a bank link.');
        }

        Schema::table('company_cash_flow_accounts', function (Blueprint $table): void {
            $table->dropForeign(['payment_source_id']);
            $table->ulid('payment_source_id')->change();
            $table->foreign('payment_source_id')->references('id')->on('payment_sources')->cascadeOnDelete();
            $table->dropColumn('fund_version');
        });
        Schema::dropIfExists('company_cash_flow_movements');
    }
};
