<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const LEGACY_SETTINGS = ['access', 'zoning', 'benefits', 'categories', 'printables', 'assistant-settings', 'portal-access'];

    public function up(): void
    {
        DB::table('nav_items')->whereIn('key', self::LEGACY_SETTINGS)->update(['web' => false]);
        DB::table('nav_items')->where('key', 'developer-settings')->update([
            'group' => 'Administration', 'order' => 1055, 'permission' => null,
        ]);

        DB::table('user_modules')->whereIn('nav_key', [...self::LEGACY_SETTINGS, 'quotations'])
            ->select('id', 'user_id')->chunkById(100, function ($assignments): void {
                $now = now();
                DB::table('user_modules')->insertOrIgnore($assignments->map(fn ($assignment): array => [
                    'user_id' => $assignment->user_id, 'nav_key' => 'developer-settings',
                    'created_at' => $now, 'updated_at' => $now,
                ])->all());
            });
    }

    public function down(): void
    {
        DB::table('nav_items')->whereIn('key', self::LEGACY_SETTINGS)->update(['web' => true]);
        DB::table('nav_items')->where('key', 'developer-settings')->update([
            'group' => 'Development', 'order' => 1302, 'permission' => 'automation.manage',
        ]);
    }
};
