<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Controllers;

use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Pricing\Models\QuotationResolution;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class QuotationResolutionController extends ApiController
{
    public function index(Request $request, Tenant $tenant): JsonResponse
    {
        abort_unless($tenant->company(), 403);
        $request->validate(['page' => ['sometimes', 'integer', 'between:1,100000']]);
        $rows = QuotationResolution::query()->orderByDesc('series_date')->orderByDesc('sequence')->paginate(15);

        return $this->payload([
            'rows' => $rows->getCollection()->map($this->document(...))->all(),
            'page' => $rows->currentPage(),
            'last_page' => $rows->lastPage(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, Tenant $tenant): JsonResponse
    {
        $company = $tenant->company();
        abort_if($company === null, 403);
        $data = $request->validate([
            'request_key' => ['required', 'uuid'],
            'estimate' => ['required', 'array:mode,service,route,customer,shipment,leadTime,rateSource,lines,subtotal,vat,total,notes,details,vatSource'],
            'estimate.mode' => ['required', 'in:air,sea,land,truck'],
            'estimate.service' => ['required', 'string', 'max:120'],
            'estimate.route' => ['required', 'string', 'max:240'],
            'estimate.customer' => ['nullable', 'string', 'max:120'],
            'estimate.shipment' => ['required', 'string', 'max:120'],
            'estimate.leadTime' => ['nullable', 'string', 'max:120'],
            'estimate.rateSource' => ['required', 'string', 'max:180'],
            'estimate.vatSource' => ['required', 'string', 'max:180'],
            'estimate.lines' => ['required', 'array', 'list', 'min:1', 'max:25'],
            'estimate.lines.*' => ['required', 'array:label,amount,source,basis'],
            'estimate.lines.*.label' => ['required', 'string', 'max:160'],
            'estimate.lines.*.amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:100000000000'],
            'estimate.lines.*.source' => ['required', 'string', 'max:250'],
            'estimate.lines.*.basis' => ['required', 'string', 'max:250'],
            'estimate.subtotal' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:100000000000'],
            'estimate.vat' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:100000000000'],
            'estimate.total' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:150000000000'],
            'estimate.notes' => ['present', 'array', 'list', 'max:12'],
            'estimate.notes.*' => ['string', 'max:300'],
            'estimate.details' => ['required', 'array:cargo,pickupAddress,deliveryAddress,contact,validUntil,resolution'],
            'estimate.details.cargo' => ['required', 'string', 'max:240'],
            'estimate.details.pickupAddress' => ['required', 'string', 'max:240'],
            'estimate.details.deliveryAddress' => ['required', 'string', 'max:240'],
            'estimate.details.contact' => ['nullable', 'string', 'max:160'],
            'estimate.details.validUntil' => ['nullable', 'date_format:Y-m-d'],
            'estimate.details.resolution' => ['required', 'string', 'max:2000'],
        ]);

        $estimate = $data['estimate'];
        $cents = static fn ($amount): int => (int) round((float) $amount * 100);
        $subtotal = array_sum(array_map(static fn (array $line): int => $cents($line['amount']), $estimate['lines']));
        $vat = (int) round($subtotal * 12 / 100);
        if ($subtotal !== $cents($estimate['subtotal']) || $vat !== $cents($estimate['vat'])
            || $subtotal + $vat !== $cents($estimate['total'])) {
            throw ValidationException::withMessages(['estimate' => 'The charge breakdown and total must agree. Recalculate the quotation.']);
        }

        $row = DB::transaction(function () use ($company, $data, $request): QuotationResolution {
            Company::query()->lockForUpdate()->findOrFail($company->id);
            $prior = QuotationResolution::query()->where('request_key', $data['request_key'])->first();
            if ($prior !== null) {
                return $prior;
            }

            $date = now(BillingCutoff::TIMEZONE)->toDateString();
            $last = QuotationResolution::query()->where('series_date', $date)
                ->orderByDesc('sequence')->lockForUpdate()->first(['sequence']);
            $sequence = ($last?->sequence ?? 0) + 1;
            abort_if($sequence > 99999, 409, 'The daily quotation resolution series is full.');

            $resolution = new QuotationResolution;
            $resolution->forceFill([
                'series_date' => $date,
                'sequence' => $sequence,
                'request_key' => $data['request_key'],
                'issued_by' => $request->user()->id,
                'estimate' => $data['estimate'],
            ])->saveOrFail();

            return $resolution;
        }, 3);

        return $this->payload($this->document($row))->setStatusCode($row->wasRecentlyCreated ? 201 : 200);
    }

    private function document(QuotationResolution $row): array
    {
        return [
            'id' => $row->id,
            'number' => $row->number(),
            'date' => $row->series_date,
            'estimate' => $row->estimate,
        ];
    }
}
