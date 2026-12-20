<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pay_run_lines', function (Blueprint $table): void {
            $table->json('crew_loan')->nullable();
        });
        Schema::table('crew_cutoff_deductions', function (Blueprint $table): void {
            $table->unsignedBigInteger('converted_cents')->default(0);
            $table->foreignUlid('converted_by_line_id')->nullable()->constrained('pay_run_lines')->restrictOnDelete();
            $table->foreignUlid('source_line_id')->nullable()->constrained('pay_run_lines')->restrictOnDelete();
            $table->unique(['source_line_id', 'installment_number'], 'crew_loan_installment_unique');
        });
    }

    public function down(): void
    {
        Schema::table('crew_cutoff_deductions', function (Blueprint $table): void {
            $table->dropUnique('crew_loan_installment_unique');
            $table->dropConstrainedForeignId('source_line_id');
            $table->dropConstrainedForeignId('converted_by_line_id');
            $table->dropColumn('converted_cents');
        });
        Schema::table('pay_run_lines', fn (Blueprint $table) => $table->dropColumn('crew_loan'));
    }
};
