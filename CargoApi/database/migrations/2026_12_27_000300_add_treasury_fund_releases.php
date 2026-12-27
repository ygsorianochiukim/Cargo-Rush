<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        DB::table('permissions')->insertOrIgnore([
            'id' => strtolower((string) Str::ulid()), 'key' => 'finance.funds.release',
            'name' => 'Release cash advances and loans', 'group' => 'Finance',
            'description' => 'Release OIC-approved payroll funds from cash on hand.',
            'position' => 210, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $permission = DB::table('permissions')->where('key', 'finance.funds.release')->soleValue('id');
        DB::table('permission_role')->insertOrIgnoreUsing(['role_id', 'permission_id'],
            DB::table('roles')->where('key', 'treasury')->whereNull('deleted_at')->select('id')
                ->selectRaw('? AS permission_id', [$permission]));
        DB::table('nav_items')->insertOrIgnore([
            'key' => 'fund-releases', 'label' => 'Cash Advance and Loan Releases', 'icon' => 'wallet',
            'route' => '/treasury/fund-releases', 'order' => 1420, 'group' => 'Treasury',
            'permission' => 'finance.funds.release', 'web' => true, 'mobile' => false,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('user_modules')->insertOrIgnoreUsing(['user_id', 'nav_key', 'created_at', 'updated_at'],
            DB::table('user_modules')->where('nav_key', 'budget-requisitions')->select('user_id')
                ->selectRaw('? AS nav_key, ? AS created_at, ? AS updated_at', ['fund-releases', $now, $now]));
    }

    public function down(): void
    {
        DB::table('user_modules')->where('nav_key', 'fund-releases')->delete();
        DB::table('nav_items')->where('key', 'fund-releases')->delete();
        DB::table('permissions')->where('key', 'finance.funds.release')->delete();
    }
};
