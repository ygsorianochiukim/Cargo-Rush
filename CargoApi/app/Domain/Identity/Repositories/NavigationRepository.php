<?php

declare(strict_types=1);

namespace App\Domain\Identity\Repositories;

use App\Domain\Identity\Models\NavItem;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Repositories\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class NavigationRepository extends Repository
{
    protected function model(): string
    {
        return NavItem::class;
    }

    public function query(): Builder
    {
        return NavItem::query()->orderBy('order')->orderBy('label');
    }

    /**
     * @param  string[]  $only
     */
    public function forClient(string $client, User $user, array $only = []): Collection
    {
        $column = $client === 'mobile' ? 'mobile' : 'web';

        return $this->query()
            ->where($column, true)
            ->get()
            ->filter(fn (NavItem $item): bool => $this->canOpen($item, $user))
            ->filter(fn (NavItem $item): bool => $only === [] || in_array($item->key, $only, true))
            ->values();
    }

    /** @return string[] */
    public function assignedKeys(int $userId): array
    {
        return DB::table('user_modules')->where('user_id', $userId)->pluck('nav_key')->all();
    }

    private function canOpen(NavItem $item, User $user): bool
    {
        if ($item->key === 'developer-settings') {
            return $user->hasPermission(Permission::DEVELOPER_ACCESS)
                || $user->hasPermission('company.manage')
                || $user->hasPermission('pricing.manage')
                || $user->hasPermission('access.view');
        }

        return $item->permission === null || $user->hasPermission($item->permission);
    }
}
