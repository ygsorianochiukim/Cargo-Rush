<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mart_loan_transitions')) {
            Schema::create('mart_loan_transitions', function (Blueprint $table): void {
                $table->ulid('id')->primary();
                $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
                $table->foreignUlid('employee_id')->constrained()->cascadeOnDelete();
                $table->foreignUlid('pay_run_line_id')->constrained()->restrictOnDelete();
                $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedBigInteger('principal_cents');
                $table->unsignedBigInteger('deduction_limit_cents');
                $table->unsignedBigInteger('scheduled_debt_cents');
                $table->unsignedTinyInteger('loan_term');
                $table->unsignedSmallInteger('loan_rate_bp');
                $table->timestamps();
            });
        }

        // MySQL commits schema changes even when a later statement fails.
        if (! Schema::hasIndex('mart_loan_transitions', ['company_id', 'employee_id', 'created_at'])) {
            Schema::table('mart_loan_transitions', function (Blueprint $table): void {
                $table->index(['company_id', 'employee_id', 'created_at'], 'mart_transition_company_employee_date_idx');
            });
        }
        if (! Schema::hasIndex('mart_loan_transitions', ['pay_run_line_id'], 'unique')) {
            Schema::table('mart_loan_transitions', function (Blueprint $table): void {
                $table->unique('pay_run_line_id');
            });
        }

        Schema::table('crew_cutoff_deductions', function (Blueprint $table): void {
            $table->unsignedBigInteger('amount_cents')->change();
            $table->unsignedBigInteger('loan_interest_cents')->nullable()->change();
            $table->foreignUlid('mart_loan_transition_id')->nullable()->constrained()->nullOnDelete();
        });
        Schema::table('store_credits', function (Blueprint $table): void {
            $table->foreignUlid('mart_loan_transition_id')->nullable()->unique()->constrained()->restrictOnDelete();
        });
        Schema::table('pay_run_line_components', function (Blueprint $table): void {
            $table->unsignedBigInteger('loan_interest_cents')->nullable()->change();
            $table->foreignUlid('crew_cutoff_deduction_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('pay_run_line_components', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('crew_cutoff_deduction_id');
            $table->unsignedInteger('loan_interest_cents')->nullable()->change();
        });
        Schema::table('store_credits', function (Blueprint $table): void {
            $table->dropUnique(['mart_loan_transition_id']);
            $table->dropConstrainedForeignId('mart_loan_transition_id');
        });
        Schema::table('crew_cutoff_deductions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('mart_loan_transition_id');
            $table->unsignedInteger('amount_cents')->change();
            $table->unsignedInteger('loan_interest_cents')->nullable()->change();
        });
        Schema::dropIfExists('mart_loan_transitions');
    }
};
