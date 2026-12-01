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
            $table->string('invoice_sender_email')->nullable();
            $table->string('invoice_sender_name', 120)->nullable();
        });

        Schema::create('invoice_email_deliveries', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->ulid('invoice_id');
            $table->ulid('customer_id')->nullable();
            $table->string('invoice_number');
            $table->timestamp('billed_at');
            $table->string('recipient_email')->nullable();
            $table->string('sender_email')->nullable();
            $table->string('sender_name')->nullable();
            $table->string('status', 16);
            $table->string('detail')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedBigInteger('triggered_by')->nullable();
            $table->timestamp('attempted_at')->nullable();
            $table->json('document')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_email_deliveries');
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn(['invoice_sender_email', 'invoice_sender_name']));
    }
};
