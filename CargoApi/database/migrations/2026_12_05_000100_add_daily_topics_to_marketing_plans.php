<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_plans', fn (Blueprint $table) => $table->json('daily_topics')->nullable());
    }

    public function down(): void
    {
        Schema::table('marketing_plans', fn (Blueprint $table) => $table->dropColumn('daily_topics'));
    }
};
