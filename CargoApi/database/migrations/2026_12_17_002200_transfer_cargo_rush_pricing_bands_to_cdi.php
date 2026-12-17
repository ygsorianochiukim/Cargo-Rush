<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Retain the migration name for installations that ran the earlier transfer.
    }

    public function down(): void
    {
    }
};
