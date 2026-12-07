<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const LINKS = [
        'cash-advance' => ['Cash Advance', 'wallet', 720],
        'loans' => ['Loans', 'billing', 730],
        'mart-utang' => ['Mart Utang', 'tag', 740],
    ];

    public function up(): void
    {
        $now = now();
        foreach (self::LINKS as $key => [$label, $icon, $order]) {
            DB::table('nav_items')->insertOrIgnore([
                'key' => $key,
                'label' => $label,
                'icon' => $icon,
                'route' => '/payroll/'.$key,
                'order' => $order,
                'mobile' => false,
                'web' => true,
                'group' => 'Payroll',
                'permission' => 'payroll.view',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        $keys = array_keys(self::LINKS);
        DB::table('user_modules')->whereIn('nav_key', $keys)->delete();
        DB::table('nav_items')->whereIn('key', $keys)->delete();
    }
};
