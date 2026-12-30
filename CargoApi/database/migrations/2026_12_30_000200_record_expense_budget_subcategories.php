<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['expenses', 'company_cash_flow_movements'] as $table) {
            Schema::table($table, fn (Blueprint $schema) => $schema->string('budget_subcategory', 60)->nullable());
        }
    }

    public function down(): void
    {
        foreach (['expenses', 'company_cash_flow_movements'] as $table) {
            Schema::table($table, fn (Blueprint $schema) => $schema->dropColumn('budget_subcategory'));
        }
    }
};
