<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Controllers;

use App\Domain\Marketing\Models\MarketingLead;
use App\Domain\Marketing\Services\WebsiteQuoteDocument;
use App\Domain\Marketing\Services\WebsiteQuoteEstimate;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WebsiteQuoteRequestController extends ApiController
{
    public function __construct(private WebsiteQuoteDocument $document, private WebsiteQuoteEstimate $estimate) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate(['page' => ['sometimes', 'integer', 'min:1'], 'search' => ['nullable', 'string', 'max:120']]);
        $query = $this->requests();
        if (! empty($input['search'])) {
            $term = '%'.$input['search'].'%';
            $query->where(fn (Builder $query) => $query->whereLike('contact_name', $term)
                ->orWhereLike('reference', $term)->orWhereLike('email', $term));
        }
        $page = $query->latest()->orderByDesc('id')->paginate(15);

        return $this->privatePayload([
            'rows' => $page->getCollection()->map($this->row(...))->all(),
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
        ]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $data = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'lines' => ['required', 'array', 'list', 'min:1', 'max:16'],
            'lines.*' => ['required', 'array:label,cents'],
            'lines.*.label' => ['required', 'string', 'max:100'],
            'lines.*.cents' => ['required', 'integer', 'between:-9999999999,9999999999'],
            'vat_cents' => ['required', 'integer', 'between:0,9999999999'],
            'valid_until' => ['nullable', 'date_format:Y-m-d'],
            'terms' => ['nullable', 'string', 'max:3000'],
        ]);
        $subtotal = array_sum(array_column($data['lines'], 'cents'));
        if ($subtotal <= 0) {
            throw ValidationException::withMessages(['lines' => 'The subtotal must be greater than zero.']);
        }

        return DB::transaction(function () use ($id, $data, $subtotal): JsonResponse {
            $lead = $this->requests()->lockForUpdate()->findOrFail($id);
            abort_unless($lead->quote_revision === (int) $data['revision'], 409, 'This quotation changed. Reload it before saving.');
            $lead->forceFill([
                'quote_pricing' => [
                    'lines' => $data['lines'],
                    'subtotal_cents' => $subtotal,
                    'vat_cents' => (int) $data['vat_cents'],
                    'total_cents' => $subtotal + (int) $data['vat_cents'],
                    'valid_until' => $data['valid_until'] ?? null,
                    'terms' => $data['terms'] ?? null,
                    'prepared_at' => now()->toIso8601String(),
                ],
                'quote_revision' => $lead->quote_revision + 1,
            ])->saveOrFail();

            return $this->privatePayload($this->row($lead));
        });
    }

    public function pdf(string $id): Response
    {
        $lead = $this->requests()->findOrFail($id);

        return response($this->document->pdf($lead), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$this->document->filename($lead).'"',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function send(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1']]);

        return DB::transaction(function () use ($id, $data): JsonResponse {
            $lead = $this->requests()->lockForUpdate()->findOrFail($id);
            abort_unless($lead->quote_revision === (int) $data['revision'], 409, 'This quotation changed. Reload it before emailing.');
            if (($lead->quote_delivery['revision'] ?? null) === $lead->quote_revision) {
                return $this->privatePayload($this->row($lead));
            }
            abort_unless(filter_var($lead->email, FILTER_VALIDATE_EMAIL), 422, 'This request has no valid customer email.');
            $mailer = $this->document->mailer();
            $this->document->email($lead, $mailer, $this->document->pdf($lead));
            $lead->forceFill(['quote_delivery' => [
                'revision' => $lead->quote_revision,
                'at' => now()->toIso8601String(),
                'pricing' => $lead->quote_pricing,
            ]])->saveOrFail();

            return $this->privatePayload($this->row($lead));
        });
    }

    private function requests(): Builder
    {
        abort_unless(app(Tenant::class)->company(), 403);

        return MarketingLead::query()->where('channel', 'website')->where(fn (Builder $query) => $query
            ->where('website_form', 'quote')
            ->orWhere(fn (Builder $query) => $query->whereNull('website_form')->where(fn (Builder $query) => $query
                ->where('reference', 'like', 'QUOTE-%')->orWhere('reference', 'like', 'CRQ-%'))));
    }

    private function row(MarketingLead $lead): array
    {
        $initialPricing = $this->estimate->forRequest($lead);

        return [
            'id' => $lead->id,
            'reference' => $lead->reference,
            'created_at' => $lead->created_at?->toIso8601String(),
            'name' => $lead->contact_name,
            'email' => $lead->email,
            'phone' => $lead->phone,
            'fields' => (object) $this->document->fields($lead),
            'legacy_notes' => $lead->quote_details === null ? $lead->notes : null,
            'estimate_cents' => $initialPricing['total_cents'] ?? null,
            'initial_pricing' => $initialPricing,
            'has_original_pdf' => isset($lead->quote_details['instant']['option']) && $lead->quote_delivery !== null,
            'pricing' => $lead->quote_pricing,
            'revision' => $lead->quote_revision,
            'sent_revision' => $lead->quote_delivery['revision'] ?? null,
            'sent_at' => $lead->quote_delivery['at'] ?? null,
            'sent_total_cents' => $lead->quote_delivery['pricing']['total_cents']
                ?? ($lead->quote_delivery !== null ? ($lead->quote_details['instant']['option']['total_cents'] ?? null) : null),
        ];
    }

    private function privatePayload(array $data): JsonResponse
    {
        return $this->payload($data)->header('Cache-Control', 'private, no-store');
    }
}
