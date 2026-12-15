<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const OIC_KEYS = ['oic', 'officer-in-charge', 'officer-in-charge-oic'];

    public function up(): void
    {
        $permissionId = DB::table('permissions')->where('key', 'finance.budget.approve')->soleValue('id');
        $now = now();

        DB::table('companies')->whereNotExists(fn ($roles) => $roles->select('id')->from('roles')
            ->whereColumn('roles.company_id', 'companies.id')->whereIn('key', self::OIC_KEYS))
            ->select('id')->chunkById(100, function ($companies) use ($now): void {
                DB::table('roles')->insertOrIgnore($companies->map(fn ($company): array => [
                    'id' => strtolower((string) Str::ulid()),
                    'company_id' => $company->id,
                    'key' => 'oic',
                    'name' => 'Officer in Charge (OIC)',
                    'description' => 'Reviews and decides budget requisitions.',
                    'position' => 120,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            });

        DB::table('permission_role')->insertOrIgnoreUsing(
            ['role_id', 'permission_id'],
            DB::table('roles')->whereNull('deleted_at')->where('status', 'active')
                ->whereIn('key', [...self::OIC_KEYS, 'general-manager'])
                ->select('id')->selectRaw('? AS permission_id', [$permissionId]),
        );
    }

    public function down(): void
    {
        // Keep company-managed roles and grants, including any assigned since this migration.
    }
};
