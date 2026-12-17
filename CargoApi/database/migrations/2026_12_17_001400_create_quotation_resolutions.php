<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quotation_resolutions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->date('series_date');
            $table->unsignedInteger('sequence');
            $table->uuid('request_key');
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->json('estimate');
            $table->timestamps();
            $table->unique(['company_id', 'series_date', 'sequence']);
            $table->unique(['company_id', 'request_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quotation_resolutions');
    }
};
