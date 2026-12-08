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
            $table->dateTime('published_at')->nullable();
            $table->index(['company_id', 'review_status', 'published_at'], 'marketing_drafts_publication_index');
        });
    }

    public function down(): void
    {
        Schema::table('marketing_drafts', function (Blueprint $table): void {
            $table->dropIndex('marketing_drafts_publication_index');
            $table->dropColumn('published_at');
        });
    }
};
