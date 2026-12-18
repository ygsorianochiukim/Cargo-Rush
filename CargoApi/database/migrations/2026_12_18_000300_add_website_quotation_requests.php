<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketing_leads', function (Blueprint $table): void {
            $table->json('quote_details')->nullable();
            $table->json('quote_pricing')->nullable();
            $table->unsignedInteger('quote_revision')->default(0);
            $table->json('quote_delivery')->nullable();
            $table->index(['company_id', 'channel', 'website_form', 'created_at'], 'marketing_leads_quote_queue');
        });
    }

    public function down(): void
    {
        Schema::table('marketing_leads', function (Blueprint $table): void {
            $table->dropIndex('marketing_leads_quote_queue');
            $table->dropColumn(['quote_details', 'quote_pricing', 'quote_revision', 'quote_delivery']);
        });
    }
};
