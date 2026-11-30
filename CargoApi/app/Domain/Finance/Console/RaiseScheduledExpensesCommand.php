<?php

declare(strict_types=1);

namespace App\Domain\Finance\Console;

use App\Domain\Finance\Services\ScheduledExpenseService;
use App\Domain\Tenancy\Console\Concerns\RunsPerCompany;
use Illuminate\Console\Command;

class RaiseScheduledExpensesCommand extends Command
{
    use RunsPerCompany;

    protected $signature = 'cargo:scheduled-expenses';

    protected $description = 'Record recurring bills in Expenses and remind the office before they are due.';

    public function handle(ScheduledExpenseService $expenses): int
    {
        return $this->eachCompany(function () use ($expenses): void {
            $this->info(sprintf('Recorded %d scheduled expenses.', $expenses->run()));
        });
    }
}
