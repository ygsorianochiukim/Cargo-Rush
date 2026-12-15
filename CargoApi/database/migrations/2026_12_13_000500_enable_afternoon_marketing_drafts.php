<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_plans', function (Blueprint $table): void {
            $table->boolean('include_afternoon')->default(false);
            $table->json('afternoon_topics')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('marketing_plans', function (Blueprint $table): void {
            $table->dropColumn(['include_afternoon', 'afternoon_topics']);
        });
    }
};
