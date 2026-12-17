<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_stores', function (Blueprint $table): void {
            $table->string('photo_path')->nullable();
            $table->index(['company_id', 'store_number']);
        });
    }

    public function down(): void
    {
        Schema::table('delivery_stores', function (Blueprint $table): void {
            $table->dropIndex(['company_id', 'store_number']);
            $table->dropColumn('photo_path');
        });
    }
};
