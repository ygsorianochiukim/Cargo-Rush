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
        Schema::table('companies', function (Blueprint $table): void {
            $table->unsignedInteger('next_billing_number')->default(0)->change();
            $table->unsignedInteger('last_billing_number')->nullable()->default(null)->change();
        });

        // The old sequence could only issue positive numbers, so zero meant unused.
        DB::table('companies')->where('last_billing_number', 0)->where('next_billing_number', 1)
            ->update(['next_billing_number' => 0]);
        DB::table('companies')->where('last_billing_number', 0)->update(['last_billing_number' => null]);
    }

    public function down(): void
    {
        DB::table('companies')->where('next_billing_number', 0)->update(['next_billing_number' => 1]);
        DB::table('companies')->whereNull('last_billing_number')->update(['last_billing_number' => 0]);

        Schema::table('companies', function (Blueprint $table): void {
            $table->unsignedInteger('next_billing_number')->default(1)->change();
            $table->unsignedInteger('last_billing_number')->default(0)->change();
        });
    }
};
