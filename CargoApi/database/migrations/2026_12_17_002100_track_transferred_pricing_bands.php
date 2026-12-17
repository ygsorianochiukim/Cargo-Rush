<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pricing_zones', function (Blueprint $table): void {
            $table->ulid('transferred_to_customer_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('pricing_zones', function (Blueprint $table): void {
            $table->dropIndex(['transferred_to_customer_id']);
            $table->dropColumn('transferred_to_customer_id');
        });
    }
};
