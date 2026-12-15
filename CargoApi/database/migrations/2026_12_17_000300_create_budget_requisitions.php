<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const PERMISSION = 'finance.budget.approve';

    public function up(): void
    {
        Schema::create('budget_requisitions', function (Blueprint $table): void {
            $table->ulid('id')->primary();
            $table->foreignUlid('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 120);
            $table->text('purpose');
            $table->unsignedBigInteger('amount_cents');
            $table->date('needed_on')->nullable();
            $table->string('status', 16)->default('pending');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status', 'id']);
            $table->index(['company_id', 'requested_by', 'id']);
        });

        $now = now();
        DB::table('permissions')->insertOrIgnore([
            'id' => strtolower((string) Str::ulid()),
            'key' => self::PERMISSION,
            'name' => 'Approve budget requisitions',
            'description' => 'Review and decide submitted budget requests.',
            'group' => 'Finance',
            'position' => 205,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $permissionId = DB::table('permissions')->where('key', self::PERMISSION)->value('id');
        foreach (DB::table('roles')->whereIn('key', ['ceo', 'chief-executive-officer', 'general-manager'])->pluck('id') as $roleId) {
            DB::table('permission_role')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }

        DB::table('nav_items')->insertOrIgnore([
            'key' => 'budget-requisitions',
            'label' => 'Budget Requisitions',
            'icon' => 'wallet',
            'route' => '/budget-requisitions',
            'order' => 545,
            'web' => true,
            'mobile' => false,
            'group' => 'Accounting',
            'permission' => 'finance.view',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::table('nav_items')->where('key', 'budget-requisitions')->delete();
        DB::table('permissions')->where('key', self::PERMISSION)->delete();
        Schema::dropIfExists('budget_requisitions');
    }
};
