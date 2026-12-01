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
        Schema::create('delivery_stores', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('address', 160);
            $table->string('contact', 120)->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();
            $table->index(['company_id', 'status', 'name']);
        });

        Schema::table('trips', function (Blueprint $table): void {
            $table->string('trip_type', 20)->default('normal');
            $table->json('delivery_stops')->nullable();
        });

        DB::table('nav_items')->insertOrIgnore([
            'key' => 'stores', 'label' => 'Store Management', 'icon' => 'map-pin',
            'route' => '/stores', 'order' => 115, 'mobile' => false, 'web' => true,
            'group' => 'Operations', 'permission' => 'trips.view',
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('nav_items')->where('key', 'stores')->delete();
        Schema::table('trips', fn (Blueprint $table) => $table->dropColumn(['trip_type', 'delivery_stops']));
        Schema::dropIfExists('delivery_stores');
    }
};
