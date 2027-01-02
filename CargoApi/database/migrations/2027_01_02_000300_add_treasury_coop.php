<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['company_cash_flow_accounts', 'company_cash_flow_movements'] as $table) {
            Schema::table($table, static function (Blueprint $table): void {
                $table->bigInteger('coop_balance_cents')->default(0);
            });
        }

        $now = now();
        DB::table('nav_items')->insertOrIgnore([
            'key' => 'treasury-coop', 'label' => 'COOP', 'icon' => 'coins',
            'route' => '/treasury/coop', 'order' => 1402, 'group' => 'Treasury',
            'permission' => 'finance.view', 'web' => true, 'mobile' => false,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('user_modules')->insertOrIgnoreUsing(['user_id', 'nav_key', 'created_at', 'updated_at'],
            DB::table('user_modules')->where('nav_key', 'treasury-dashboard')->select('user_id')
                ->selectRaw('? AS nav_key, ? AS created_at, ? AS updated_at', ['treasury-coop', $now, $now]));
    }

    public function down(): void
    {
        if (DB::table('company_cash_flow_movements')->where('coop_balance_cents', '<>', 0)->exists()
            || DB::table('company_cash_flow_accounts')->where('coop_balance_cents', '<>', 0)->exists()) {
            throw new RuntimeException('Cannot remove COOP while it has a balance or transaction history.');
        }

        DB::table('user_modules')->where('nav_key', 'treasury-coop')->delete();
        DB::table('nav_items')->where('key', 'treasury-coop')->delete();
        foreach (['company_cash_flow_movements', 'company_cash_flow_accounts'] as $table) {
            Schema::table($table, static fn (Blueprint $table) => $table->dropColumn('coop_balance_cents'));
        }
    }
};
