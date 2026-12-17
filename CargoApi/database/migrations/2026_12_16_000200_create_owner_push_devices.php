<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_push_devices', function (Blueprint $table): void {
            $table->foreignId('access_token_id')->primary()->constrained('personal_access_tokens')->cascadeOnDelete();
            $table->foreignUlid('trucker_id')->constrained()->cascadeOnDelete();
            $table->string('expo_token')->nullable()->unique();
        });

        Schema::create('owner_trip_pushes', function (Blueprint $table): void {
            $table->foreignId('access_token_id')->constrained('owner_push_devices', 'access_token_id')->cascadeOnDelete();
            $table->foreignUlid('trip_id')->constrained()->cascadeOnDelete();
            $table->timestamp('scheduled_at');
            $table->primary(['access_token_id', 'trip_id', 'scheduled_at']);
            $table->index('scheduled_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_trip_pushes');
        Schema::dropIfExists('owner_push_devices');
    }
};
