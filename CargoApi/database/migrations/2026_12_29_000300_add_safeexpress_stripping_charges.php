<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_logs', function (Blueprint $table): void {
            $table->unsignedSmallInteger('stripping_box_count')->nullable();
            $table->unsignedInteger('stripping_rate_cents')->nullable();
        });
        Schema::table('invoices', fn (Blueprint $table) => $table->json('stripping_charge')->nullable());
    }

    public function down(): void
    {
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('stripping_charge'));
        Schema::table('delivery_logs', fn (Blueprint $table) => $table->dropColumn(['stripping_box_count', 'stripping_rate_cents']));
    }
};
