<?php

namespace App\Providers;

use App\Domain\Identity\Models\User;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        Gate::define('manage-delivery-stores-on-mobile', fn (User $user): bool => $user->canManageDeliveryStoresOnMobile());
        Gate::define('capture-delivery-branches', fn (User $user): bool => $user->canCaptureDeliveryBranches());
        Gate::define('view-delivery-stores-on-mobile', fn (User $user): bool => $user->canManageDeliveryStoresOnMobile() || $user->canCaptureDeliveryBranches());
    }
}
