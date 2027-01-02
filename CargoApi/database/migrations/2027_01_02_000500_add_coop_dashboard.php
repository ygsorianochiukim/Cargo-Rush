<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        DB::table('nav_items')->insertOrIgnore([
            'key' => 'coop-dashboard', 'label' => 'COOP Dashboard', 'icon' => 'dashboard',
            'route' => '/coop/dashboard', 'order' => 1240, 'group' => 'Coop',
            'permission' => 'finance.view', 'web' => true, 'mobile' => false,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('user_modules')->insertOrIgnoreUsing(['user_id', 'nav_key', 'created_at', 'updated_at'],
            DB::table('user_modules')->where('nav_key', 'treasury-coop')->select('user_id')
                ->selectRaw('? AS nav_key, ? AS created_at, ? AS updated_at', ['coop-dashboard', $now, $now]));
    }

    public function down(): void
    {
        DB::table('user_modules')->where('nav_key', 'coop-dashboard')->delete();
        DB::table('nav_items')->where('key', 'coop-dashboard')->delete();
    }
};
