<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_fuel_reviews', function (Blueprint $table): void {
            $table->unsignedBigInteger('uploaded_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('billing_fuel_reviews', fn (Blueprint $table) => $table->dropColumn('uploaded_by'));
    }
};
