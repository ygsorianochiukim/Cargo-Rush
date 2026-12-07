<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_reels', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->string('status', 24)->default('ideas');
            $table->text('brief')->nullable();
            $table->json('ideas');
            $table->json('sources');
            $table->unsignedTinyInteger('idea_index')->nullable();
            $table->json('scenes')->nullable();
            $table->ulid('render_id')->nullable();
            $table->string('failure_reason')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->string('published_url', 500)->nullable();
            $table->json('review')->nullable();
            $table->unsignedInteger('revision')->default(0);
            $table->timestamps();
            $table->index(['company_id', 'updated_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_reels');
    }
};
