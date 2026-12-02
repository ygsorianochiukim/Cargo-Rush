<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pricing_brackets', function (Blueprint $table): void {
            $table->unsignedInteger('driver_salary_cents')->nullable();
            $table->unsignedInteger('helper_salary_cents')->nullable();
            $table->unsignedInteger('allowance_cents')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pricing_brackets', function (Blueprint $table): void {
            $table->dropColumn(['driver_salary_cents', 'helper_salary_cents', 'allowance_cents']);
        });
    }
};
