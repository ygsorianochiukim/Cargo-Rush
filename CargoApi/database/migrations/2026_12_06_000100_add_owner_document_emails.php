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
            $table->string('trip_ticket_email', 254)->nullable();
            $table->string('billing_email', 254)->nullable();
        });

        Schema::create('owner_document_deliveries', function (Blueprint $table): void {
            $table->string('id', 64)->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->foreignUlid('trucker_id')->constrained()->cascadeOnDelete();
            $table->string('recipient', 254);
            $table->string('kind', 20);
            $table->ulid('trip_id')->nullable();
            $table->date('cutoff_start')->nullable();
            $table->date('cutoff_end')->nullable();
            $table->string('status', 16);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_document_deliveries');
        Schema::table('truckers', function (Blueprint $table): void {
            $table->dropColumn(['trip_ticket_email', 'billing_email']);
        });
    }
};
