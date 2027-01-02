<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

return new class extends Migration
{
    public function up(): void
    {
        $pending = DB::table('users')
            ->where('must_change_password', true)
            ->where('developer_access', false)
            ->whereNotIn('role', ['administrator', 'customer', 'trucker', 'trucker_driver'])
            ->whereIn('company_id', DB::table('companies')->select('id')->where('status', 'active')->whereNull('deleted_at'))
            ->whereExists(function (Builder $employees): void {
                $employees->from('employees')
                    ->whereColumn('employees.user_id', 'users.id')
                    ->whereColumn('employees.company_id', 'users.company_id')
                    ->where('employees.status', 'active')
                    ->whereNull('employees.deleted_at');
            });

        // Recheck eligibility on write so a concurrent first sign-in always wins.
        foreach ((clone $pending)->select('id')->lazyById() as $user) {
            (clone $pending)->where('id', $user->id)->update([
                'password' => Hash::make(config('cargo.hr.default_password')),
                'temporary_password_expires_at' => null,
                'remember_token' => null,
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Previous password hashes cannot be restored. Never overwrite personal passwords.
    }
};
