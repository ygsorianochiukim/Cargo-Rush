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
        Schema::table('employees', fn (Blueprint $table) => $table->boolean('withholding_tax_enabled')->default(false));
        Schema::table('pay_run_lines', function (Blueprint $table): void {
            $table->boolean('withholding_tax_enabled')->default(false);
            $table->unsignedBigInteger('calculated_withholding_tax_cents')->default(0);
        });

        DB::table('pay_run_lines')->where('withholding_tax_cents', '>', 0)->update([
            'withholding_tax_enabled' => true,
            'calculated_withholding_tax_cents' => DB::raw('withholding_tax_cents'),
        ]);
    }

    public function down(): void
    {
        Schema::table('pay_run_lines', fn (Blueprint $table) => $table->dropColumn([
            'withholding_tax_enabled', 'calculated_withholding_tax_cents',
        ]));
        Schema::table('employees', fn (Blueprint $table) => $table->dropColumn('withholding_tax_enabled'));
    }
};
