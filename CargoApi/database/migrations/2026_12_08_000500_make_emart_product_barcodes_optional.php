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
        Schema::table('emart_products', function (Blueprint $table): void {
            $table->string('barcode', 64)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('emart_products')->whereNull('barcode')->exists()) {
            throw new RuntimeException('Assign barcodes to the remaining eMart products before rolling back this migration.');
        }

        Schema::table('emart_products', function (Blueprint $table): void {
            $table->string('barcode', 64)->nullable(false)->change();
        });
    }
};
