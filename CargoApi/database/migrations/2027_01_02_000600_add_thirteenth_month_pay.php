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
        Schema::create('thirteenth_month_entries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('employee_id')->constrained();
            $table->unsignedSmallInteger('year');
            $table->bigInteger('basic_cents');
            $table->bigInteger('adjustment_cents');
            $table->unsignedBigInteger('outside_cents');
            $table->string('note', 500)->nullable();
            $table->unsignedBigInteger('gross_cents');
            $table->unsignedBigInteger('withheld_cents');
            $table->string('funding_source', 32)->nullable();
            $table->string('budget_subcategory', 60)->nullable();
            $table->foreignUlid('journal_entry_id')->nullable()->constrained();
            $table->foreignId('created_by')->constrained('users');
            $table->timestamps(6);
            $table->index(['company_id', 'year', 'employee_id'], 'thirteenth_employee_year');
        });

        $now = now();
        DB::table('nav_items')->insertOrIgnore([
            'key' => 'thirteenth-month', 'label' => '13th Month Pay', 'icon' => 'wallet',
            'route' => '/payroll/thirteenth-month', 'order' => 715, 'group' => 'Payroll',
            'permission' => 'payroll.view', 'web' => true, 'mobile' => false,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('user_modules')->insertOrIgnoreUsing(['user_id', 'nav_key', 'created_at', 'updated_at'],
            DB::table('user_modules')->whereIn('nav_key', ['payroll', 'crew-payroll'])->distinct()->select('user_id')
                ->selectRaw('? AS nav_key, ? AS created_at, ? AS updated_at', ['thirteenth-month', $now, $now]));
    }

    public function down(): void
    {
        DB::table('user_modules')->where('nav_key', 'thirteenth-month')->delete();
        DB::table('nav_items')->where('key', 'thirteenth-month')->delete();
        Schema::dropIfExists('thirteenth_month_entries');
    }
};
