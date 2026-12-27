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
        Schema::table('vehicles', fn (Blueprint $table) => $table->json('chiller_profile')->nullable());

        foreach (DB::table('companies')->pluck('id') as $companyId) {
            $exists = DB::table('truck_sizes')->where('company_id', $companyId)
                ->where(fn ($sizes) => $sizes->where('cbm', 22)->orWhere('key', 'chilled-22-cbm'))->exists();
            if (! $exists) {
                DB::table('truck_sizes')->insert([
                    'id' => strtolower((string) Str::ulid()), 'company_id' => $companyId,
                    'key' => 'chilled-22-cbm', 'name' => '22 CBM / 6W Forward Van', 'cbm' => 22,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('vehicles', fn (Blueprint $table) => $table->dropColumn('chiller_profile'));
    }
};
