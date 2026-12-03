<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dispatch_records', function (Blueprint $table): void {
            $table->string('odometer_photo_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('dispatch_records', function (Blueprint $table): void {
            $table->dropColumn('odometer_photo_path');
        });
    }
};
