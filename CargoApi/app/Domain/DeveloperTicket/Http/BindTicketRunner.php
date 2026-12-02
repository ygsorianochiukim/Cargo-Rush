<?php

declare(strict_types=1);

namespace App\Domain\DeveloperTicket\Http;

use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class BindTicketRunner
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) config('developer-tickets.runner_token');
        abort_unless(strlen($token) >= 32 && hash_equals($token, $request->bearerToken() ?? ''), 401);

        $repository = (string) config('developer-tickets.repository');
        $company = Company::query()->where('code', config('developer-tickets.company'))->first();
        abort_unless(
            $company?->isActive() && preg_match('/\A[A-Za-z0-9][A-Za-z0-9-]*\/[A-Za-z0-9][A-Za-z0-9_.-]*\z/', $repository),
            503,
            'The developer ticket runner needs a company and GitHub repository.',
        );

        return app(Tenant::class)->use($company, fn () => $next($request));
    }
}
