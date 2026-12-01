<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('nav_items')->where('key', 'fleet-dashboard')->update([
            'group' => 'Fleet',
            'order' => 205,
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('nav_items')->where('key', 'fleet-dashboard')->update([
            'group' => 'Operations',
            'order' => 105,
            'updated_at' => now(),
        ]);
    }
};
