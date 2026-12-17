<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('published_rate_books', function (Blueprint $table): void {
            $table->string('id', 40)->primary();
            $table->string('label', 120);
            $table->json('rates');
        });

        Schema::table('companies', function (Blueprint $table): void {
            $table->string('default_quote_source', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->dropColumn('default_quote_source');
        });

        Schema::dropIfExists('published_rate_books');
    }
};
