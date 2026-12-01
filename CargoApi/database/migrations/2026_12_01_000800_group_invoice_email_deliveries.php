<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_email_deliveries', function (Blueprint $table): void {
            $table->json('invoice_ids')->nullable();
            $table->json('invoice_numbers')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('invoice_email_deliveries', fn (Blueprint $table) => $table->dropColumn(['invoice_ids', 'invoice_numbers']));
    }
};
