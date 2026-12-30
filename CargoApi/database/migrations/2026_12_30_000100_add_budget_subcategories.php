<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->json('budget_subcategories')->nullable();
        });
        Schema::table('budget_requisitions', function (Blueprint $table): void {
            $table->string('budget_subcategory', 60)->nullable();
        });
        Schema::table('payroll_fund_requests', function (Blueprint $table): void {
            $table->string('funding_source', 20)->nullable();
            $table->string('budget_subcategory', 60)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payroll_fund_requests', function (Blueprint $table): void {
            $table->dropColumn(['funding_source', 'budget_subcategory']);
        });
        Schema::table('budget_requisitions', fn (Blueprint $table) => $table->dropColumn('budget_subcategory'));
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn('budget_subcategories'));
    }
};
