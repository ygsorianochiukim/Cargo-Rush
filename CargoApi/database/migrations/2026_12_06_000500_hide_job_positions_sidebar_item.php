<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('nav_items')->where('key', 'job-positions')->update(['web' => false]);
    }

    public function down(): void
    {
        DB::table('nav_items')->where('key', 'job-positions')->update(['web' => true]);
    }
};
