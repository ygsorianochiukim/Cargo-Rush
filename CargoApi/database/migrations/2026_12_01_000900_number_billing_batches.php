<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->unsignedInteger('next_billing_number')->default(1);
            $table->unsignedInteger('last_billing_number')->default(0);
        });
        Schema::table('invoices', fn (Blueprint $table) => $table->string('billing_number', 9)->nullable());
        Schema::table('invoice_email_deliveries', fn (Blueprint $table) => $table->string('billing_number', 9)->nullable());
    }

    public function down(): void
    {
        Schema::table('invoice_email_deliveries', fn (Blueprint $table) => $table->dropColumn('billing_number'));
        Schema::table('invoices', fn (Blueprint $table) => $table->dropColumn('billing_number'));
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn(['next_billing_number', 'last_billing_number']));
    }
};
