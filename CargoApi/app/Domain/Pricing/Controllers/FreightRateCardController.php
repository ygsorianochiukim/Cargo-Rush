<?php

declare(strict_types=1);

namespace App\Domain\Pricing\Controllers;

use App\Domain\Pricing\Models\FreightRate;
use App\Domain\Pricing\Models\FreightService;
use App\Domain\Pricing\Services\FreightDocuments;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class FreightRateCardController extends ApiController
{
    public function index(Request $request, string $mode): JsonResponse
    {
        $services = FreightService::forMode($mode);
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'service' => ['nullable', Rule::in(array_column($services, 'value'))],
            'origin' => ['nullable', 'string', 'max:100'],
            'destination' => ['nullable', 'string', 'max:100'],
        ]);
        $query = $this->rates($mode);
        if (isset($filters['service'])) {
            $query->where('service', $filters['service']);
        }
        foreach (['origin', 'destination'] as $location) {
            if (isset($filters[$location])) {
                $query->whereLike($location, '%'.$filters[$location].'%');
            }
        }

        $page = $filters === [] ? null : $query->paginate($this->perPage($request), page: $request->integer('page', 1));

        return $this->payload([
            'services' => array_map(fn (FreightService $service) => [
                'id' => $service->value, 'label' => $service->label(), 'unit' => $service->unit(),
            ], $services),
            'rates' => ($page?->getCollection() ?? $query->get())->map($this->row(...)),
            ...($page === null ? [] : ['pagination' => [
                'page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ]]),
        ]);
    }

    public function store(Request $request, string $mode): JsonResponse
    {
        return $this->write($request, $mode, new FreightRate);
    }

    public function update(Request $request, string $mode, string $id): JsonResponse
    {
        return $this->write($request, $mode, $this->rates($mode)->findOrFail($id));
    }

    public function sheet(string $mode, Tenant $tenant, FreightDocuments $documents): Response
    {
        $company = $tenant->company();
        abort_if($company === null, 403);

        return $this->pdf($documents->sheet($company, $mode, $this->rates($mode)->where('listed', true)->get()), "$mode-freight-rate-card.pdf");
    }

    public function quote(Request $request, string $mode, string $id, Tenant $tenant, FreightDocuments $documents): Response
    {
        $company = $tenant->company();
        abort_if($company === null, 403);
        $rate = $this->rates($mode)->findOrFail($id);
        abort_if($rate->base_cents === null, 422, 'Enter prices for this route before preparing a quotation.');
        $data = $request->validate([
            'quantity_milli' => ['required', 'integer', 'between:1,100000000'],
            'customer' => ['nullable', 'string', 'max:120'],
        ]);

        return $this->pdf($documents->quote($company, $mode, $rate, (int) $data['quantity_milli'], $data['customer'] ?? null), "$mode-freight-quotation.pdf");
    }

    private function rates(string $mode): Builder
    {
        return FreightRate::query()->whereIn('service', array_column(FreightService::forMode($mode), 'value'))
            ->orderBy('service')->orderBy('origin')->orderBy('destination');
    }

    private function write(Request $request, string $mode, FreightRate $rate): JsonResponse
    {
        $prices = ['included_milli', 'base_cents', 'excess_cents', 'bulk_excess_cents'];
        $data = $request->validate([
            'service' => ['required', Rule::in(array_column(FreightService::forMode($mode), 'value'))],
            'origin' => ['required', 'string', 'max:100'],
            'destination' => ['required', 'string', 'max:100'],
            'included_milli' => ['present', 'nullable', 'required_with:base_cents,excess_cents,bulk_excess_cents', 'integer', 'between:1,100000000'],
            'base_cents' => ['present', 'nullable', 'required_with:included_milli,excess_cents,bulk_excess_cents', 'integer', 'between:0,99999999'],
            'excess_cents' => ['present', 'nullable', 'required_with:included_milli,base_cents,bulk_excess_cents', 'integer', 'between:0,99999999'],
            'bulk_excess_cents' => ['nullable', Rule::prohibitedIf($request->input('service') !== FreightService::AirGeneral->value), 'integer', 'between:0,99999999'],
            'lead_time' => ['present', 'nullable', 'string', 'max:100'],
            'listed' => ['required', 'boolean'],
        ]);
        foreach ($prices as $price) {
            if (isset($data[$price])) {
                $data[$price] = (int) $data[$price];
            }
        }
        if ($data['service'] !== FreightService::AirGeneral->value || $data['base_cents'] === null) {
            $data['bulk_excess_cents'] = null;
        }
        try {
            $rate->fill($data)->saveOrFail();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['destination' => 'This service already has a rate for that origin and destination.']);
        }

        return $this->payload($this->row($rate));
    }

    private function row(FreightRate $rate): array
    {
        return $rate->only(['id', 'service', 'origin', 'destination', 'included_milli', 'base_cents', 'excess_cents', 'bulk_excess_cents', 'lead_time', 'listed']);
    }

    private function pdf(string $content, string $filename): Response
    {
        return response($content, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
