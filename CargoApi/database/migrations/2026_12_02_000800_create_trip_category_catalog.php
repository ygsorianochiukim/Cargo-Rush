<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trip_category_options', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained();
            $table->string('name', 48);
            $table->string('normalized_name', 100);
            $table->timestamps();
            $table->unique(['company_id', 'normalized_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trip_category_options');
    }
};
