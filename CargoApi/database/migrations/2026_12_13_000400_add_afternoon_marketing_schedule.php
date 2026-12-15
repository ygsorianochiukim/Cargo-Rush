<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_profiles', function (Blueprint $table): void {
            $table->string('second_publish_time', 5)->nullable();
        });
        Schema::table('marketing_plans', function (Blueprint $table): void {
            $table->dateTime('second_publish_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('marketing_plans', function (Blueprint $table): void {
            $table->dropColumn('second_publish_at');
        });
        Schema::table('marketing_profiles', function (Blueprint $table): void {
            $table->dropColumn('second_publish_time');
        });
    }
};
