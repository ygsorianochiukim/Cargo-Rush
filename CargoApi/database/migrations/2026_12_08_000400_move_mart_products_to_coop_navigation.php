<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->moveMartProducts('Coop', 1250);
    }

    public function down(): void
    {
        $this->moveMartProducts('Payroll', 750);
    }

    private function moveMartProducts(string $group, int $order): void
    {
        DB::table('nav_items')->where('key', 'emart')->update([
            'group' => $group,
            'order' => $order,
            'updated_at' => now(),
        ]);
    }
};
