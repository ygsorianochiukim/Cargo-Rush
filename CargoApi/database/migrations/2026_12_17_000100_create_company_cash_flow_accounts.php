<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_cash_flow_accounts', function (Blueprint $table): void {
            $table->foreignUlid('company_id')->primary()->constrained()->cascadeOnDelete();
            $table->foreignUlid('payment_source_id')->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('company_cash_flow_accounts');
    }
};
