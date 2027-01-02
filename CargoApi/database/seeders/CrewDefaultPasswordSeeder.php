<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Console\Command;
use Illuminate\Database\Seeder;
use RuntimeException;

/** Run explicitly during supervised onboarding, never as part of DatabaseSeeder. */
final class CrewDefaultPasswordSeeder extends Seeder
{
    public function run(): void
    {
        if (! $this->command || $this->command->option('no-interaction')) {
            throw new RuntimeException('Run CrewDefaultPasswordSeeder in an interactive terminal.');
        }

        // Share the confirmation and eligibility checks with the Artisan command.
        if ($this->command->call('cargo:seed-crew-passwords', ['--apply' => true]) !== Command::SUCCESS) {
            throw new RuntimeException('Crew password setup failed. Review the message above.');
        }
    }
}
