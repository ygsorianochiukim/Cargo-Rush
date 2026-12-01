<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vehicles', fn (Blueprint $table) => $table->unsignedTinyInteger('rent_due_day')->nullable());
        Schema::table('expenses', fn (Blueprint $table) => $table->date('rent_period')->nullable());
    }

    public function down(): void
    {
        Schema::table('expenses', fn (Blueprint $table) => $table->dropColumn('rent_period'));
        Schema::table('vehicles', fn (Blueprint $table) => $table->dropColumn('rent_due_day'));
    }
};
