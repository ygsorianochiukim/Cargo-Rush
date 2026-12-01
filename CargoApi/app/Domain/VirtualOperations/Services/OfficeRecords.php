<?php

declare(strict_types=1);

namespace App\Domain\VirtualOperations\Services;

use App\Domain\Identity\Models\User;
use App\Domain\Shared\Http\Middleware\RequirePermission;
use App\Domain\Tenancy\Http\Middleware\BindTenant;
use App\Domain\Tenancy\Http\Middleware\ForgetTenant;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Pipeline;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class OfficeRecords
{
    // These are matched Laravel route patterns, so a record ID can never select an export or admin endpoint.
    private const ROUTES = [
        'Operations' => [
            'dashboard/kpis', 'dashboard/fleet', 'dashboard/deliveries', 'dashboard/activity', 'dashboard/assets',
            'trips', 'trips/{trip}', 'trips/{trip}/history', 'trips/{trip}/costs',
            'dispatch', 'dispatch/{dispatch}', 'delivery-logs', 'delivery-logs/{delivery}', 'delivery-logs/report', 'gps',
        ],
        'Fleet and assets' => [
            'vehicles', 'vehicles/{vehicle}', 'vehicles/{vehicle}/maintenance', 'maintenance', 'maintenance/{job}',
            'drivers', 'drivers/{driver}', 'truckers', 'truckers/available', 'truckers/{trucker}',
            'truckers/{trucker}/vehicles', 'inspections', 'incidents', 'incidents/{incident}',
            'assets', 'assets/{asset}', 'assets/report', 'assets/custodians', 'assets/turnovers', 'asset-categories',
        ],
        'HR and payroll' => [
            'employees', 'employees/overview', 'employees/{employee}', 'employees/{employee}/contracts',
            'employees/{employee}/store-credits', 'employees/{employee}/pay-components', 'applicants', 'applicants/pipeline',
            'applicants/{applicant}', 'hr/time-off', 'hr/leave', 'hr/undertime', 'hr/performance',
            'hr/performance/{employee}', 'payroll', 'payroll/{run}', 'payroll/periods',
            'payroll/crew-report', 'payroll/crew-report/{employee}',
        ],
        'Finance, customers and suppliers' => [
            'dashboard/business', 'dashboard/trucks', 'dashboard/trucks/{truck}', 'dashboard/receivables',
            'finance/sales', 'finance/profitability', 'finance/summary', 'finance/truck-report', 'finance/expense-lines',
            'finance/receivable-lines', 'finance/payables', 'finance/payables/trucks', 'finance/payables/owners', 'truckers/{trucker}/wallet',
            'billing', 'billing/totals', 'billing/aging', 'billing/{invoice}', 'billing/statement/{customer}',
            'payments', 'payments/{payment}', 'payment-sources', 'expenses', 'expenses/{expense}', 'expenses/report', 'expenses/categories',
            'expenses/scheduled', 'fuel', 'fuel/budget', 'fuel/trips', 'accounting/statements/income',
            'accounting/statements/balance-sheet', 'accounting/accounts', 'accounting/accounts/{account}',
            'accounting/journal', 'accounting/journal/{entry}', 'accounting/ledger', 'accounting/ledger/accounts/{account}',
            'accounting/ledger/trial-balance', 'customers', 'customers/{customer}', 'customers/{customer}/history',
            'suppliers', 'suppliers/{supplier}', 'suppliers/{supplier}/history', 'pricing/card', 'pricing/zones', 'pricing/diesel',
        ],
    ];

    public function __construct(private readonly Router $router, private readonly Tenant $tenant) {}

    public function catalogue(): string
    {
        return collect(self::ROUTES)->map(fn (array $paths, string $area) => $area.': '.implode(', ', $paths))->implode("\n");
    }

    public function read(User $actor, string $path, array $query): string
    {
        if ($this->tenant->id() === null || $actor->company_id !== $this->tenant->id()) {
            return '{"error":"Record access is unavailable."}';
        }

        if (strlen($path) > 180 || ! preg_match('/^[a-zA-Z0-9-]+(?:\/[a-zA-Z0-9-]+)*$/D', $path)) {
            return '{"error":"Use a relative path from the record catalogue."}';
        }

        $query = array_filter($query, fn ($value, $key) => is_string($key) && preg_match('/^[a-z_]+$/D', $key)
            && is_scalar($value) && strlen((string) $value) <= 200, ARRAY_FILTER_USE_BOTH);
        $query = array_slice($query, 0, 16);
        $query['per_page'] = max(1, min(25, (int) ($query['per_page'] ?? 15)));
        $query['page'] = max(1, min(10000, (int) ($query['page'] ?? 1)));
        $request = Request::create('/api/v1/'.$path, 'GET', $query, server: ['HTTP_ACCEPT' => 'application/json']);
        $request->setUserResolver(fn () => $actor);

        try {
            $route = clone $this->router->getRoutes()->match($request);
        } catch (NotFoundHttpException|MethodNotAllowedHttpException) {
            return '{"error":"This path is not in the record catalogue."}';
        }

        if (! in_array(substr($route->uri(), strlen('api/v1/')), array_merge(...array_values(self::ROUTES)), true)) {
            return '{"error":"This path is not in the record catalogue."}';
        }

        $middleware = $this->router->gatherRouteMiddleware($route);
        if (! in_array(BindTenant::class, $middleware, true) || ! in_array(Authenticate::class.':sanctum', $middleware, true)) {
            return '{"error":"Record access is unavailable."}';
        }

        // The outer action already authenticated this actor. Keep route permissions, tenancy and bindings,
        // without starting a new browser session or replacing the actor with the bot account.
        // Check permission before resolving record IDs so a denied lookup cannot reveal whether a record exists.
        $permissions = array_filter($middleware, fn (string $name) => str_starts_with($name, RequirePermission::class.':'));
        $middleware = array_diff($middleware, [
            ForgetTenant::class,
            EnsureFrontendRequestsAreStateful::class,
            Authenticate::class.':sanctum',
            ThrottleRequests::class.':api',
            BindTenant::class,
            ...$permissions,
        ]);
        $middleware = [BindTenant::class, ...$permissions, ...$middleware];
        $request->setRouteResolver(fn () => $route);
        $original = app('request');
        app()->instance('request', $request);
        Facade::clearResolvedInstance('request');

        try {
            $response = (new Pipeline(app()))->send($request)->through($middleware)
                ->then(fn (Request $request) => Router::toResponse($request, $route->run()));
        } finally {
            app()->instance('request', $original);
            Facade::clearResolvedInstance('request');
        }

        if (! $response->isSuccessful() || ! $response instanceof JsonResponse) {
            return match ($response->getStatusCode()) {
                401, 403 => '{"error":"Your Cargo Rush account cannot view this record."}',
                404 => '{"error":"This record was not found."}',
                422 => '{"error":"These filters were rejected. Check the dates or look up the record ID first."}',
                default => '{"error":"This record lookup is unavailable."}',
            };
        }

        $data = json_decode((string) $response->getContent(), true);
        $result = json_encode($this->sanitize(array_intersect_key((array) $data, ['data' => true, 'meta' => true])), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

        return strlen($result) <= 16000 ? $result : '{"error":"This result was too large. Use a narrower filter or a smaller per_page."}';
    }

    private function sanitize(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match('/password|secret|token|api_key|bank_account|(?:sss|philhealth|pagibig|tin)_(?:number|no)\b|(?:url|path)\z/i', $key)) {
                unset($data[$key]);
            } elseif (is_array($value)) {
                $data[$key] = $this->sanitize($value);
            }
        }

        return $data;
    }
}
