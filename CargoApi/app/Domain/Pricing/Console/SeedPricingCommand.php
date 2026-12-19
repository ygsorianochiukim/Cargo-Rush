<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Console;

use Database\Seeders\CargorushPricingSeeder;
use Illuminate\Console\Command;
use RuntimeException;

class SeedPricingCommand extends Command
{
    protected $signature = 'cargo:seed-pricing {--dry-run : Preview additions without writing prices}';

    protected $description = 'Install CargoRush pricing, quotations and independent customer rate cards';

    public function handle(CargorushPricingSeeder $seeder): int
    {
        $dryRun = (bool) $this->option('dry-run');
        try {
            $report = $seeder->install($dryRun);
        } catch (RuntimeException $error) {
            $this->error($error->getMessage());

            return self::FAILURE;
        }

        $this->table(['CargoRush pricing', $dryRun ? 'Would add' : 'Added'], collect($report)
            ->map(fn (int $count, string $section) => [$section, $count])->values()->all());

        return self::SUCCESS;
    }
}
