<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const COSTS = ['driver_salary_cents', 'helper_salary_cents', 'allowance_cents'];

    public function up(): void
    {
        Schema::table('trips', function (Blueprint $table): void {
            foreach (self::COSTS as $column) {
                $table->unsignedBigInteger($column)->nullable();
            }
        });
        Schema::table('delivery_logs', function (Blueprint $table): void {
            foreach (self::COSTS as $column) {
                $table->unsignedBigInteger('posted_'.$column)->default(0);
            }
        });
    }

    public function down(): void
    {
        Schema::table('delivery_logs', fn (Blueprint $table) => $table->dropColumn(
            array_map(fn (string $column) => 'posted_'.$column, self::COSTS),
        ));
        Schema::table('trips', fn (Blueprint $table) => $table->dropColumn(self::COSTS));
    }
};
