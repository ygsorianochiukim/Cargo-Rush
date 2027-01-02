<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->move('Coop', 'Cash Advance Budget', 1260);
    }

    public function down(): void
    {
        $this->move('Treasury', 'COOP', 1402);
    }

    private function move(string $group, string $label, int $order): void
    {
        DB::table('nav_items')->where('key', 'treasury-coop')->update([
            'group' => $group,
            'label' => $label,
            'order' => $order,
            'updated_at' => now(),
        ]);
    }
};
