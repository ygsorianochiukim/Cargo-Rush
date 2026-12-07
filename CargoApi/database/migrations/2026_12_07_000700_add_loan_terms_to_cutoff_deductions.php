<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('crew_cutoff_deductions', function (Blueprint $table): void {
            $table->unsignedTinyInteger('loan_term')->nullable();
            $table->unsignedTinyInteger('installment_number')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('crew_cutoff_deductions', function (Blueprint $table): void {
            $table->dropColumn(['loan_term', 'installment_number']);
        });
    }
};
