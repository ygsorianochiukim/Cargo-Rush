<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shareholder_documents', function (Blueprint $table): void {
            $table->string('document_company', 16)->default('cargo_rush');
            $table->index(['company_id', 'document_company', 'id'], 'shareholder_documents_company_tab');
        });
    }

    public function down(): void
    {
        Schema::table('shareholder_documents', function (Blueprint $table): void {
            $table->dropIndex('shareholder_documents_company_tab');
            $table->dropColumn('document_company');
        });
    }
};
