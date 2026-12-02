<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('developer_ticket_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignUlid('developer_ticket_id')->constrained()->cascadeOnDelete();
            $table->string('author', 16);
            $table->string('author_name');
            $table->text('body');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['developer_ticket_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('developer_ticket_messages');
    }
};
