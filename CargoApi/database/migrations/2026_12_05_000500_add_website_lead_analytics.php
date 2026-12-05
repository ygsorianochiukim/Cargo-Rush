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
            $table->string('website_form', 10)->nullable();
            $table->index(['company_id', 'created_at']);
        });
        Schema::create('marketing_website_activity', function (Blueprint $table): void {
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->date('activity_date');
            $table->string('path', 32);
            $table->string('event', 16);
            $table->unsignedBigInteger('total')->default(0);
            $table->primary(['company_id', 'activity_date', 'path', 'event']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_website_activity');
        Schema::table('marketing_leads', function (Blueprint $table): void {
            $table->dropIndex(['company_id', 'created_at']);
            $table->dropColumn('website_form');
        });
    }
};
