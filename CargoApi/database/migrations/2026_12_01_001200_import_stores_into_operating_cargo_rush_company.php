<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $import = require __DIR__.'/2026_12_01_001100_import_cargo_rush_delivery_stores.php';
        $import->up();
    }

    public function down(): void
    {
        // Imported stores may already be linked to trips.
    }
};
