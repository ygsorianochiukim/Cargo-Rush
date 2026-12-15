<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        DB::table('nav_items')->where('key', 'budget-requisitions')->update([
            'label' => 'Budget Requests',
            'order' => 1400,
            'group' => 'Treasury',
            'updated_at' => $now,
        ]);

        DB::table('nav_items')->insertOrIgnore([
            'key' => 'budget-approvals',
            'label' => 'Budget Approvals',
            'icon' => 'clipboard',
            'route' => '/budget-approvals',
            'order' => 1410,
            'web' => true,
            'mobile' => false,
            'group' => 'Treasury',
            'permission' => 'finance.budget.approve',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // The combined menu previously exposed both views to assigned approvers.
        DB::table('user_modules')->insertOrIgnoreUsing(
            ['user_id', 'nav_key', 'created_at', 'updated_at'],
            DB::table('user_modules')->where('nav_key', 'budget-requisitions')
                ->select('user_id')->selectRaw('? AS nav_key, ? AS created_at, ? AS updated_at', ['budget-approvals', $now, $now]),
        );
    }

    public function down(): void
    {
        DB::table('user_modules')->where('nav_key', 'budget-approvals')->delete();
        DB::table('nav_items')->where('key', 'budget-approvals')->delete();
        DB::table('nav_items')->where('key', 'budget-requisitions')->update([
            'label' => 'Budget Requisitions',
            'order' => 545,
            'group' => 'Accounting',
            'updated_at' => now(),
        ]);
    }
};
