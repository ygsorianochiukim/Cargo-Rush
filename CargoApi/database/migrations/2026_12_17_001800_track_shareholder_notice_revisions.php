<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shareholder_resolutions', function (Blueprint $table): void {
            $table->foreignUlid('supersedes_id')->nullable()->unique()
                ->constrained('shareholder_resolutions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('shareholder_resolutions', function (Blueprint $table): void {
            $table->dropForeign(['supersedes_id']);
            $table->dropUnique(['supersedes_id']);
            $table->dropColumn('supersedes_id');
        });
    }
};
