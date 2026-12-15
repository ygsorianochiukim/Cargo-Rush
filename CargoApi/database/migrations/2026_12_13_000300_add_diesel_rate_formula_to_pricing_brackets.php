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
            $table->json('diesel_rate_formula')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('pricing_brackets', function (Blueprint $table): void {
            $table->dropColumn('diesel_rate_formula');
        });
    }
};
