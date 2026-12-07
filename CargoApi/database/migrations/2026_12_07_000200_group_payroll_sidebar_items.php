<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const GROUP_STARTS = [
        'Development' => [1000, 1300],
        'Administration' => [900, 1000],
        'Support' => [800, 900],
        'Custodian' => [700, 800],
    ];

    public function up(): void
    {
        foreach (self::GROUP_STARTS as $group => [$previous, $next]) {
            $this->moveGroup($group, $previous, $next);
        }

        $this->movePayrollLinks('Payroll', 700, 710);
    }

    public function down(): void
    {
        $this->movePayrollLinks('People', 640, 645);

        foreach (array_reverse(self::GROUP_STARTS, true) as $group => [$previous, $next]) {
            $this->moveGroup($group, $next, $previous);
        }
    }

    private function moveGroup(string $group, int $from, int $to): void
    {
        DB::table('nav_items')
            ->where('group', $group)
            ->whereBetween('order', [$from, $from + 99])
            ->increment('order', $to - $from);
    }

    private function movePayrollLinks(string $group, int $officeOrder, int $crewOrder): void
    {
        DB::table('nav_items')->where('key', 'payroll')->update(['group' => $group, 'order' => $officeOrder]);
        DB::table('nav_items')->where('key', 'crew-payroll')->update(['group' => $group, 'order' => $crewOrder]);
    }
};
