<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('delivery_stores', function (Blueprint $table): void {
            $table->string('name', 120)->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('delivery_stores')->whereNull('name')->select('id', 'store_number', 'address')
            ->chunkById(100, function ($stores): void {
                foreach ($stores as $store) {
                    DB::table('delivery_stores')->where('id', $store->id)
                        ->update(['name' => Str::substr($store->store_number ?? $store->address, 0, 120)]);
                }
            });

        Schema::table('delivery_stores', function (Blueprint $table): void {
            $table->string('name', 120)->nullable(false)->change();
        });
    }
};
