<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_interviews', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->json('application');
            $table->json('questions');
            $table->json('answers');
            $table->json('assessment')->nullable();
            $table->string('decision', 25)->nullable();
            $table->text('reviewer_note')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'submitted_at']);
        });

        Schema::create('interview_settings', function (Blueprint $table): void {
            $table->foreignUlid('company_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('model', 120)->default('gpt-4.1-mini');
            $table->text('api_token')->nullable();
            $table->boolean('interview_enabled')->default(false);
            $table->boolean('review_enabled')->default(true);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('interview_settings');
        Schema::dropIfExists('job_interviews');
    }
};
