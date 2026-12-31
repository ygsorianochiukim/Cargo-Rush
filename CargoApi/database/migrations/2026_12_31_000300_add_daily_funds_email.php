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
        Schema::table('assistant_settings', function (Blueprint $table): void {
            $table->string('daily_funds_email', 254)->nullable();
        });

        // Seed only the approved Cargo Rush contact, without publishing the address in source.
        $company = DB::table('companies')->where('code', 'cargorush-trucking-services')
            ->whereNull('deleted_at')->first(['id', 'contact_email']);
        $email = strtolower(trim((string) ($company->contact_email ?? '')));
        if (hash('sha256', $email) === '5e6751a50b39107634ddd865c1206ac7e07288c1325c3962ae3c3aacb3c17110') {
            DB::table('assistant_settings')->where('company_id', $company->id)->update(['daily_funds_email' => $email]);
        }
    }

    public function down(): void
    {
        Schema::table('assistant_settings', function (Blueprint $table): void {
            $table->dropColumn('daily_funds_email');
        });
    }
};
