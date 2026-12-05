<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_prospects', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->string('domain');
            $table->string('name', 160);
            $table->string('source_url', 1000);
            $table->string('sector', 80);
            $table->string('region', 80);
            $table->string('email')->nullable();
            $table->string('subject', 150);
            $table->text('body');
            $table->string('status', 20)->default('draft');
            $table->timestamp('attempted_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'domain']);
            $table->index(['company_id', 'attempted_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_prospects');
    }
};
