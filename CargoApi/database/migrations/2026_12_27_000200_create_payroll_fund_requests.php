<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('budget_requisitions', function (Blueprint $table): void {
            $table->timestamp('received_at')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::create('payroll_fund_requests', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('employee_id')->nullable()->constrained();
            $table->foreignId('requested_by')->constrained('users');
            $table->string('kind', 16);
            $table->unsignedBigInteger('amount_cents');
            $table->string('note', 500)->nullable();
            $table->unsignedSmallInteger('loan_term')->nullable();
            $table->unsignedInteger('rate_bp')->nullable();
            $table->string('status', 16)->default('pending');
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('disbursed_by')->nullable()->constrained('users');
            $table->timestamp('disbursed_at')->nullable();
            $table->string('payment_reference', 120)->nullable();
            $table->foreignUlid('deduction_id')->nullable()->constrained('crew_cutoff_deductions');
            $table->timestamps();
            $table->index(['company_id', 'kind', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_fund_requests');
        Schema::table('budget_requisitions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('received_by');
            $table->dropColumn('received_at');
        });
    }
};
