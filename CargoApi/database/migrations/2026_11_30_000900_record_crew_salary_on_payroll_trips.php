<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pay_run_line_trips', function (Blueprint $table): void {
            $table->string('seat', 10)->nullable();
            $table->unsignedBigInteger('salary_cents')->nullable();
            $table->unsignedBigInteger('costed_cents')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('pay_run_line_trips', fn (Blueprint $table) => $table->dropColumn(['seat', 'salary_cents', 'costed_cents']));
    }
};
