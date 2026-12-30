<?php

declare(strict_types=1);

namespace App\Domain\Finance\Controllers;

use App\Domain\Finance\Services\TreasuryDashboard;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\JsonResponse;

class TreasuryDashboardController extends ApiController
{
    public function __invoke(Tenant $tenant, TreasuryDashboard $dashboard): JsonResponse
    {
        $companyId = $tenant->id();
        abort_if($companyId === null || $tenant->isNobody(), 403);

        return $this->payload($dashboard->summary($companyId))->header('Cache-Control', 'private, no-store');
    }
}
