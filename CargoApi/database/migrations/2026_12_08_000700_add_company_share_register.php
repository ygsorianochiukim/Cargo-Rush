<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->json('share_register')->nullable();
        });

        DB::table('permissions')->insertOrIgnore([
            'id' => strtolower((string) Str::ulid()),
            'key' => 'shareholders.view',
            'name' => 'View shareholder dashboard',
            'group' => 'Company',
            'description' => 'Read company financial summaries and shareholdings in the shareholder portal.',
            'position' => 900,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('permissions')->where('key', 'shareholders.view')->delete();

        Schema::table('companies', function (Blueprint $table): void {
            $table->dropColumn('share_register');
        });
    }
};
