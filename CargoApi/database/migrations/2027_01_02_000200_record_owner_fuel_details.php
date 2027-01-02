<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fuel_records', fn (Blueprint $table) => $table->boolean('paid_by_owner')->default(false));
        Schema::table('delivery_fuel_entries', fn (Blueprint $table) => $table->string('receipt_no', 40)->nullable());
        Schema::table('trucker_wallet_entries', fn (Blueprint $table) => $table->json('owner_fuel_charges')->nullable());
    }

    public function down(): void
    {
        Schema::table('trucker_wallet_entries', fn (Blueprint $table) => $table->dropColumn('owner_fuel_charges'));
        Schema::table('delivery_fuel_entries', fn (Blueprint $table) => $table->dropColumn('receipt_no'));
        Schema::table('fuel_records', fn (Blueprint $table) => $table->dropColumn('paid_by_owner'));
    }
};
