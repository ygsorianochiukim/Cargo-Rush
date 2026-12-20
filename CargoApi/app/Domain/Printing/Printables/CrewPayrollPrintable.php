<?php

declare(strict_types=1);

namespace App\Domain\Printing\Printables;

use App\Domain\Printing\Support\Layout as L;

final class CrewPayrollPrintable extends PayrollRegisterPrintable
{
    public function key(): string
    {
        return 'crew-payroll-summary';
    }

    public function name(): string
    {
        return 'Crew payroll';
    }

    public function description(): string
    {
        return 'One row per paid employee in the selected crew group.';
    }

    public function tables(): array
    {
        return ['register' => [
            ['key' => 'employee', 'label' => 'Employee', 'width' => 76],
            ['key' => 'role', 'label' => 'Role', 'width' => 29],
            ['key' => 'basic', 'label' => 'Basic pay', 'align' => 'right'],
            ['key' => 'gross', 'label' => 'Gross pay', 'align' => 'right'],
            ['key' => 'deductions', 'label' => 'Deductions', 'align' => 'right'],
            ['key' => 'net', 'label' => 'Take-home pay', 'align' => 'right'],
        ]];
    }

    public function defaults(): array
    {
        return L::make([
            L::text('title', 'Title', 'top', 0, 0, 175, 'Crew payroll · {{run.group}}', ['size' => 15, 'bold' => true]),
            L::text('company', 'Company', 'top', 175, 0, 98, '{{company.name}}', ['align' => 'right', 'size' => 10]),
            L::text('period', 'Cutoff', 'top', 0, 9, 175, '{{run.period}} · {{run.reference}} · {{run.state}}', ['size' => 10]),
            L::text('pay_date', 'Pay date', 'top', 175, 9, 98, 'Pay date {{run.pay_date}}', ['align' => 'right', 'size' => 10]),
            L::line('rule', 'Header rule', 'top', 0, 17, 273),
            L::table('register', 'Crew payroll', 'register', $this->tables()['register'], 1, ['size' => 9, 'striped' => true, 'space_before' => 0]),
        ], 21, 0, 12);
    }

    public function data(array $run): array
    {
        $role = $run['selected_role'] ?? 'all';
        $lines = collect($run['lines'])->filter(static fn (array $line): bool => $line['basic_cents'] > 0
            && ($role === 'all' || ($line['crew_role'] ?? strtolower(trim($line['position'] ?? ''))) === $role))->values();
        $rows = $lines->map(static fn (array $line): array => [
            'employee' => $line['name'],
            'role' => ucfirst($line['crew_role'] ?? $line['position'] ?? 'Crew'),
            'basic' => self::peso($line['basic_cents']),
            'gross' => self::peso($line['gross_cents']),
            'deductions' => self::peso($line['deductions_cents']),
            'net' => self::peso($line['net_cents']),
        ])->all();
        $total = [
            'employee' => 'Total ('.$lines->count().')', 'role' => '',
            'basic' => self::peso($lines->sum('basic_cents')),
            'gross' => self::peso($lines->sum('gross_cents')),
            'deductions' => self::peso($lines->sum('deductions_cents')),
            'net' => self::peso($lines->sum('net_cents')),
        ];

        return ['pages' => [[
            'values' => [
                ...$this->runValues($run),
                'run.group' => match ($role) {
                    'driver' => 'Drivers', 'helper' => 'Helpers', default => 'All crew',
                },
                'run.staff_count' => (string) $lines->count(),
                'run.gross' => $total['gross'], 'run.deductions' => $total['deductions'], 'run.net' => $total['net'],
            ],
            'tables' => ['register' => ['rows' => $rows, 'foot' => [$total]]],
        ]]];
    }
}
