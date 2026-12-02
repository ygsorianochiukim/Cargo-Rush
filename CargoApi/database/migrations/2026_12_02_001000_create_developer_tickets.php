<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('developer_tickets', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reporter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reporter_name');
            $table->string('title', 160);
            $table->text('description');
            $table->string('page', 255);
            $table->string('screenshot_path')->nullable();
            $table->string('status', 24)->default('queued');
            $table->ulid('attempt')->nullable();
            $table->string('repository')->nullable();
            $table->unsignedInteger('pr_number')->nullable();
            $table->string('pr_status', 32)->nullable();
            $table->text('agent_summary')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'status', 'created_at']);
            $table->index(['company_id', 'reporter_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('developer_tickets');
    }
};
