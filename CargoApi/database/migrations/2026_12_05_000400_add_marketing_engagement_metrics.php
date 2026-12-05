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
            $table->unsignedBigInteger('campaign_link_clicks')->nullable();
            $table->unsignedBigInteger('facebook_views')->nullable();
            $table->unsignedBigInteger('facebook_clicks')->nullable();
            $table->timestamp('insights_checked_at')->nullable();
            $table->index(['review_status', 'insights_checked_at']);
        });
    }

    public function down(): void
    {
        Schema::table('marketing_drafts', function (Blueprint $table): void {
            $table->dropIndex(['review_status', 'insights_checked_at']);
            $table->dropColumn(['campaign_link_clicks', 'facebook_views', 'facebook_clicks', 'insights_checked_at']);
        });
    }
};
