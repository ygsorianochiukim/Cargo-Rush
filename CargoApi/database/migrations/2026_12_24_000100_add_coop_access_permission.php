<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('permissions')->insertOrIgnore([
            'id' => strtolower((string) Str::ulid()),
            'key' => 'coop.access',
            'name' => 'Access Coop eMart',
            'group' => 'Company',
            'description' => 'Use the employee store with a linked active employee record.',
            'position' => 910,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('permissions')->where('key', 'coop.access')->delete();
    }
};
