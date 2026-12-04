<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_plans', function (Blueprint $table): void {
            $table->string('facebook_page_id', 20)->nullable();
            $table->dateTime('first_publish_at')->nullable();
        });
        Schema::table('marketing_drafts', function (Blueprint $table): void {
            $table->string('review_status')->nullable();
            $table->dateTime('publish_at')->nullable();
            $table->unsignedInteger('review_revision')->default(1);
            $table->string('discord_review_message_id', 20)->nullable();
            $table->string('facebook_post_id', 64)->nullable();
            $table->index(['review_status', 'publish_at']);
        });
    }

    public function down(): void
    {
        Schema::table('marketing_drafts', function (Blueprint $table): void {
            $table->dropIndex(['review_status', 'publish_at']);
            $table->dropColumn(['review_status', 'publish_at', 'review_revision', 'discord_review_message_id', 'facebook_post_id']);
        });
        Schema::table('marketing_plans', function (Blueprint $table): void {
            $table->dropColumn(['facebook_page_id', 'first_publish_at']);
        });
    }
};
