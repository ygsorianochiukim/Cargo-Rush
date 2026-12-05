<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_drafts', function (Blueprint $table): void {
            $table->dateTime('original_publish_at')->nullable();
            $table->unsignedTinyInteger('posted_now_day')->nullable();
            $table->foreignUlid('replaces_draft_id')->nullable()->unique()->constrained('marketing_drafts')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('marketing_drafts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('replaces_draft_id');
            $table->dropColumn(['original_publish_at', 'posted_now_day']);
        });
    }
};
