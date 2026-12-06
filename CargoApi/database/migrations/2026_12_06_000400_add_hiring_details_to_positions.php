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
        Schema::table('positions', function (Blueprint $table): void {
            $table->text('job_description')->nullable();
            $table->json('qualifications')->nullable();
        });

        DB::table('nav_items')->insertOrIgnore([
            'key' => 'job-positions',
            'label' => 'Job Positions',
            'icon' => 'badge',
            'route' => '/job-positions',
            'order' => 605,
            'mobile' => false,
            'web' => true,
            'group' => 'People',
            'permission' => 'hr.manage',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('user_modules')->where('nav_key', 'job-positions')->delete();
        DB::table('nav_items')->where('key', 'job-positions')->delete();

        Schema::table('positions', function (Blueprint $table): void {
            $table->dropColumn(['job_description', 'qualifications']);
        });
    }
};
