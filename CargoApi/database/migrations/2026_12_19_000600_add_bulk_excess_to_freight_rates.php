<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('freight_rates', function (Blueprint $table): void {
            $table->unsignedInteger('bulk_excess_cents')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('freight_rates', fn (Blueprint $table) => $table->dropColumn('bulk_excess_cents'));
    }
};
