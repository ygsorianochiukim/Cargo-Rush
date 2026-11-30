<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('scheduled_expenses', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('category_id')->constrained('expense_categories')->restrictOnDelete();
            $table->string('name', 120);
            $table->string('payee', 120)->nullable();
            $table->unsignedBigInteger('amount_cents');
            $table->boolean('is_vatable')->default(false);
            $table->unsignedTinyInteger('interval_months')->default(1);
            $table->unsignedTinyInteger('due_day');
            $table->date('next_due_on');
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->index(['company_id', 'active', 'next_due_on']);
        });

        Schema::table('expenses', function (Blueprint $table): void {
            $table->foreignUlid('scheduled_expense_id')->nullable()->constrained()->nullOnDelete();
            $table->date('scheduled_due_on')->nullable();
            $table->unique(['scheduled_expense_id', 'scheduled_due_on'], 'expenses_scheduled_occurrence_unique');
        });
    }

    public function down(): void
    {
        Schema::table('expenses', function (Blueprint $table): void {
            $table->dropUnique('expenses_scheduled_occurrence_unique');
            $table->dropConstrainedForeignId('scheduled_expense_id');
            $table->dropColumn('scheduled_due_on');
        });
        Schema::dropIfExists('scheduled_expenses');
    }
};
