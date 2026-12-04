<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_profiles', function (Blueprint $table): void {
            $table->string('facebook_test_page_id', 20)->nullable();
            $table->text('facebook_test_page_token')->nullable();
            $table->string('discord_reviewer_id', 20)->nullable();
            $table->string('publish_time', 5)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('marketing_profiles', function (Blueprint $table): void {
            $table->dropColumn(['facebook_test_page_id', 'facebook_test_page_token', 'discord_reviewer_id', 'publish_time']);
        });
    }
};
