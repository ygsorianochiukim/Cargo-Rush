<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_reels', function (Blueprint $table): void {
            $table->json('photos')->nullable();
            $table->string('facebook_page_id', 20)->nullable();
            $table->string('facebook_video_id', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('marketing_reels', function (Blueprint $table): void {
            $table->dropColumn(['photos', 'facebook_page_id', 'facebook_video_id']);
        });
    }
};
