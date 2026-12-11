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
        Schema::table('companies', function (Blueprint $table): void {
            $table->json('payroll_deduction_settings')->nullable();
        });
        Schema::table('crew_cutoff_deductions', function (Blueprint $table): void {
            $table->boolean('apply_to_payroll')->default(false);
            $table->unsignedSmallInteger('loan_rate_bp')->nullable();
            $table->unsignedInteger('loan_interest_cents')->nullable();
        });
        Schema::table('pay_run_line_components', function (Blueprint $table): void {
            $table->unsignedInteger('loan_interest_cents')->nullable();
        });

        DB::table('nav_items')->insertOrIgnore([
            'key' => 'developer-settings', 'label' => 'Settings', 'icon' => 'gauge',
            'route' => '/settings', 'order' => 1302, 'mobile' => false, 'web' => true,
            'group' => 'Development', 'permission' => 'automation.manage',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('user_modules')->where('nav_key', 'developer-settings')->delete();
        DB::table('nav_items')->where('key', 'developer-settings')->delete();
        Schema::table('pay_run_line_components', fn (Blueprint $table) => $table->dropColumn('loan_interest_cents'));
        Schema::table('crew_cutoff_deductions', fn (Blueprint $table) => $table->dropColumn(['apply_to_payroll', 'loan_rate_bp', 'loan_interest_cents']));
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn('payroll_deduction_settings'));
    }
};
