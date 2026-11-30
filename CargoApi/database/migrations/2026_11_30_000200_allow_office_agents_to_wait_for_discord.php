<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('virtual_office_agents', function (Blueprint $table): void {
            $table->string('discord_guild_id', 20)->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('virtual_office_agents')->whereNull('discord_guild_id')->update(['discord_guild_id' => '']);

        Schema::table('virtual_office_agents', function (Blueprint $table): void {
            $table->string('discord_guild_id', 20)->nullable(false)->change();
        });
    }
};
