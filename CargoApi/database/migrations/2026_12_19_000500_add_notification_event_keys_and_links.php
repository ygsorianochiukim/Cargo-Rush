<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notification_items', function (Blueprint $table): void {
            $table->string('event_key', 100)->nullable();
            $table->string('action_url')->nullable();
            $table->unique(['company_id', 'user_id', 'event_key'], 'notification_items_event_unique');
        });
    }

    public function down(): void
    {
        Schema::table('notification_items', function (Blueprint $table): void {
            $table->dropUnique('notification_items_event_unique');
            $table->dropColumn(['event_key', 'action_url']);
        });
    }
};
