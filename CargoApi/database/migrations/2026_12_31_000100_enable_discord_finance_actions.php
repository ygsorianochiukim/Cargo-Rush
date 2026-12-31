<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assistant_settings', function (Blueprint $table): void {
            $table->boolean('discord_finance_actions')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('assistant_settings', function (Blueprint $table): void {
            $table->dropColumn('discord_finance_actions');
        });
    }
};
