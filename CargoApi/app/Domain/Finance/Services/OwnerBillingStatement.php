<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Tenancy\Services\LogoStore;
use App\Domain\Tenancy\Support\Tenant;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as Document;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

class OwnerBillingStatement
{
    public function __construct(private readonly Tenant $tenant, private readonly LogoStore $logos) {}

    public function download(array $owner, array $cutoff): Response
    {
        return $this->document($owner, $cutoff)->download($this->filename($owner, $cutoff));
    }

    public function filename(array $owner, array $cutoff): string
    {
        $name = rtrim(substr(Str::slug($owner['name']), 0, 80), '-') ?: 'owner';

        return "statement-of-account-{$name}-{$cutoff['start']}-to-{$cutoff['end']}.pdf";
    }

    public function document(array $owner, array $cutoff): Document
    {
        return Pdf::loadView('pdf.owner-billing-statement', $this->data($owner, $cutoff))->setPaper('a3', 'landscape');
    }

    /** @return array<string, mixed> */
    public function data(array $owner, array $cutoff): array
    {
        $company = $this->tenant->company();
        $costsByTrip = collect($cutoff['costs'])->filter(fn (array $cost): bool => isset($cost['trip_id']))->groupBy('trip_id');
        $rows = collect($cutoff['runs'])->where('counted', true)->map(static function (array $run) use ($costsByTrip): array {
            $costs = $costsByTrip->get($run['trip_id'], collect());
            $wages = $costs->where('kind', OwnerPayablesService::WAGES);

            return [
                ...$run,
                'driver_salary_cents' => (int) $wages->where('seat', 'driver')->sum('cents'),
                'helper_salary_cents' => (int) $wages->where('seat', 'helper')->sum('cents'),
                'fuel_cents' => (int) $costs->where('kind', OwnerPayablesService::FUEL)->sum('cents'),
                'allowance_cents' => (int) $costs->where('kind', OwnerPayablesService::ALLOWANCE)->sum('cents'),
                'total_wages_cents' => (int) $wages->sum('cents'),
                'run_net_cents' => $run['share_cents'] - (int) $costs->sum('cents'),
            ];
        })->sortBy([['plate', 'asc'], ['on', 'asc'], ['reference', 'asc']])->values();

        return [
            'company' => $company,
            'logo' => in_array($company?->code, ['cargo-rush', 'cargorush'], true)
                ? 'data:image/png;base64,'.base64_encode(file_get_contents(resource_path('images/cargorush-trucking-services.png')))
                : $this->logos->dataUri($company?->logo_path),
            'owner' => $owner,
            'cutoff' => $cutoff,
            'rows' => $rows,
            'fuelCharges' => collect($cutoff['costs'])->where('kind', OwnerPayablesService::FUEL)->values(),
            'cost_adjustment_cents' => $cutoff['costs_cents'] - $cutoff['wages_cents'] - $cutoff['fuel_cents']
                - $cutoff['allowance_cents'] - $cutoff['maintenance_cents'],
        ];
    }
}
