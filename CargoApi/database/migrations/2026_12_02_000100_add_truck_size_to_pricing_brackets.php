<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pricing_brackets', function (Blueprint $table): void {
            $table->foreignUlid('truck_size_id')->nullable()->constrained('truck_sizes');
        });
    }

    public function down(): void
    {
        Schema::table('pricing_brackets', fn (Blueprint $table) => $table->dropConstrainedForeignId('truck_size_id'));
    }
};
