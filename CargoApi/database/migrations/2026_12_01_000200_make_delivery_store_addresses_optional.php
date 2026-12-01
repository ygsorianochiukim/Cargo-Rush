<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_stores', function (Blueprint $table): void {
            $table->string('address', 160)->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('delivery_stores')->whereNull('address')->update(['address' => '']);

        Schema::table('delivery_stores', function (Blueprint $table): void {
            $table->string('address', 160)->nullable(false)->change();
        });
    }
};
