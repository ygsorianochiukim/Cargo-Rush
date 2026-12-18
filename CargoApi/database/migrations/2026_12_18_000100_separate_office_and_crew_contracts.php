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
        Schema::table('contracts', function (Blueprint $table): void {
            $table->string('payroll_scope', 10)->nullable();
        });

        DB::table('contracts')->whereIn('employee_id', DB::table('employees')
            ->select('id')->whereNotNull('driver_id'))->update(['payroll_scope' => 'crew']);
        DB::table('contracts')->whereNull('payroll_scope')->update(['payroll_scope' => 'office']);
    }

    public function down(): void
    {
        Schema::table('contracts', fn (Blueprint $table) => $table->dropColumn('payroll_scope'));
    }
};
