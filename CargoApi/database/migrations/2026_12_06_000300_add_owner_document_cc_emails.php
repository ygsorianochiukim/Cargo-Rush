<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('truckers', function (Blueprint $table): void {
            $table->string('trip_ticket_cc_email', 254)->nullable();
            $table->string('billing_cc_email', 254)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('truckers', function (Blueprint $table): void {
            $table->dropColumn(['trip_ticket_cc_email', 'billing_cc_email']);
        });
    }
};
