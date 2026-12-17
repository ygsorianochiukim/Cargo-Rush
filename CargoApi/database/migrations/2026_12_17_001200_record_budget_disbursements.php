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
            $table->foreignUlid('reapplied_from_id')->nullable()->unique()->constrained('budget_requisitions')->nullOnDelete();
            $table->string('funding_source', 32)->nullable();
            $table->string('payment_reference', 120)->nullable();
            $table->foreignUlid('payment_source_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('disbursed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('disbursed_on')->nullable();
            $table->timestamp('disbursed_at')->nullable();
            $table->timestamp('disbursement_cancelled_at')->nullable();
            $table->index(['company_id', 'disbursed_on']);
        });
    }

    public function down(): void
    {
        Schema::table('budget_requisitions', function (Blueprint $table): void {
            $table->dropUnique(['reapplied_from_id']);
            $table->dropConstrainedForeignId('reapplied_from_id');
            $table->dropConstrainedForeignId('payment_source_id');
            $table->dropConstrainedForeignId('disbursed_by');
            $table->dropIndex(['company_id', 'disbursed_on']);
            $table->dropColumn(['funding_source', 'payment_reference', 'disbursed_on', 'disbursed_at', 'disbursement_cancelled_at']);
        });
    }
};
