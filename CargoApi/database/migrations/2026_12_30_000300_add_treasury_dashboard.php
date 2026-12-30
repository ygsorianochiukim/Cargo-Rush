<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        DB::table('nav_items')->where('key', 'budget-requisitions')->where('order', 1400)->update(['order' => 1405]);
        DB::table('nav_items')->insertOrIgnore([
            'key' => 'treasury-dashboard', 'label' => 'Treasury Dashboard', 'icon' => 'dashboard',
            'route' => '/treasury/dashboard', 'order' => 1400, 'group' => 'Treasury',
            'permission' => 'finance.view', 'web' => true, 'mobile' => false,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('user_modules')->insertOrIgnoreUsing(['user_id', 'nav_key', 'created_at', 'updated_at'],
            DB::table('user_modules')->where('nav_key', 'budget-requisitions')->select('user_id')
                ->selectRaw('? AS nav_key, ? AS created_at, ? AS updated_at', ['treasury-dashboard', $now, $now]));
    }

    public function down(): void
    {
        DB::table('user_modules')->where('nav_key', 'treasury-dashboard')->delete();
        DB::table('nav_items')->where('key', 'treasury-dashboard')->delete();
        DB::table('nav_items')->where('key', 'budget-requisitions')->where('order', 1405)->update(['order' => 1400]);
    }
};
