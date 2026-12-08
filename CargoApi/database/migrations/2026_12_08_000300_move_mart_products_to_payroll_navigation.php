<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        DB::table('nav_items')->updateOrInsert(['key' => 'emart'], fn (bool $exists): array => [
            'label' => 'Mart Products',
            'icon' => 'tag',
            'route' => '/emart',
            'order' => 750,
            'mobile' => false,
            'web' => true,
            'group' => 'Payroll',
            'permission' => 'payroll.manage',
            ...($exists ? [] : ['created_at' => $now]),
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::table('nav_items')->where('key', 'emart')->update([
            'label' => 'eMart',
            'order' => 550,
            'group' => 'Accounting',
            'updated_at' => now(),
        ]);
    }
};
