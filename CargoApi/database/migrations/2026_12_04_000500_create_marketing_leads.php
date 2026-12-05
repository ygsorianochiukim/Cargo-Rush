<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_leads', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('marketing_draft_id')->nullable()->constrained()->nullOnDelete();
            $table->string('channel', 16);
            $table->string('reference', 100)->nullable();
            $table->char('event_key', 64);
            $table->timestamps();
            $table->unique(['company_id', 'channel', 'event_key']);
            $table->index(['company_id', 'marketing_draft_id', 'channel']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_leads');
    }
};
