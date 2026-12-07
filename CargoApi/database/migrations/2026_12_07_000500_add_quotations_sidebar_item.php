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
            'key' => 'quotations',
            'label' => 'Quotations',
            'icon' => 'clipboard',
            'route' => '/quotations',
            'order' => 305,
            'mobile' => false,
            'web' => true,
            'group' => 'Sales & Billing',
            'permission' => 'pricing.view',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::table('user_modules')->where('nav_key', 'quotations')->delete();
        DB::table('nav_items')->where('key', 'quotations')->delete();
    }
};
