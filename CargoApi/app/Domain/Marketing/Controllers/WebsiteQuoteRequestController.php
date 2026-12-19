<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Controllers;

use App\Domain\Billing\Services\TaxService;
use App\Domain\Marketing\Models\MarketingLead;
use App\Domain\Marketing\Services\QuotationEmail;
use App\Domain\Marketing\Services\WebsiteQuoteDocument;
use App\Domain\Marketing\Services\WebsiteQuoteEstimate;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\RateBook;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class WebsiteQuoteRequestController extends ApiController
{
    public function __construct(
        private WebsiteQuoteDocument $document,
        private WebsiteQuoteEstimate $estimate,
        private RateBook $rates,
    ) {}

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
            'vat_inclusive' => ['sometimes', 'boolean'],
            'vat_cents' => [Rule::requiredIf(! $request->boolean('vat_inclusive')), 'integer', 'between:0,9999999999'],
            'valid_until' => ['nullable', 'date_format:Y-m-d'],
            'terms' => ['nullable', 'string', 'max:3000'],
        ]);
        $charges = array_sum(array_column($data['lines'], 'cents'));
        if ($charges <= 0) {
            throw ValidationException::withMessages(['lines' => 'The charge total must be greater than zero.']);
        }

        $vatInclusive = (bool) ($data['vat_inclusive'] ?? false);
        $subtotal = $vatInclusive ? TaxService::roundDiv($charges * 10_000, 10_000 + $this->vatRateBp()) : $charges;
        $vat = $vatInclusive ? $charges - $subtotal : (int) $data['vat_cents'];

        return DB::transaction(function () use ($id, $data, $vatInclusive, $subtotal, $vat): JsonResponse {
            $lead = $this->requests()->lockForUpdate()->findOrFail($id);
            abort_unless($lead->quote_revision === (int) $data['revision'], 409, 'This quotation changed. Reload it before saving.');
            $lead->forceFill([
                'quote_pricing' => [
                    'lines' => $data['lines'],
                    'vat_inclusive' => $vatInclusive,
                    'subtotal_cents' => $subtotal,
                    'vat_cents' => $vat,
                    'total_cents' => $subtotal + $vat,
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

    public function send(Request $request, string $id, QuotationEmail $email): JsonResponse
    {
        $data = $request->validate(['revision' => ['required', 'integer', 'min:1']]);
        $revision = (int) $data['revision'];
        $lead = $this->requests()->findOrFail($id);
        if ($this->alreadySent($lead, $revision)) {
            return $this->privatePayload($this->row($lead));
        }

        // Do not hold the row lock while waiting for the AI provider.
        $mailer = $this->document->mailer();
        $content = $email->compose($lead, $this->document->fields($lead));

        return DB::transaction(function () use ($id, $revision, $content, $mailer): JsonResponse {
            $lead = $this->requests()->lockForUpdate()->findOrFail($id);
            if ($this->alreadySent($lead, $revision)) {
                return $this->privatePayload($this->row($lead));
            }
            $this->document->email($lead, $mailer, $this->document->pdf($lead), $content);
            $lead->forceFill(['quote_delivery' => [
                'revision' => $lead->quote_revision,
                'at' => now()->toIso8601String(),
                'pricing' => $lead->quote_pricing,
                'email' => array_intersect_key($content, array_flip(['subject', 'caption', 'body', 'source'])),
            ]])->saveOrFail();

            return $this->privatePayload($this->row($lead));
        });
    }

    private function alreadySent(MarketingLead $lead, int $revision): bool
    {
        abort_unless($lead->quote_revision === $revision && $lead->quote_pricing !== null, 409, 'This quotation changed. Reload it before emailing.');
        if (($lead->quote_delivery['revision'] ?? null) === $revision) {
            return true;
        }
        abort_unless(filter_var($lead->email, FILTER_VALIDATE_EMAIL), 422, 'This request has no valid customer email.');

        return false;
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
            'vat_rate_bp' => $this->vatRateBp(),
            'initial_pricing' => $initialPricing,
            'has_original_pdf' => isset($lead->quote_details['instant']['option']) && $lead->quote_delivery !== null,
            'pricing' => $lead->quote_pricing,
            'revision' => $lead->quote_revision,
            'sent_revision' => $lead->quote_delivery['revision'] ?? null,
            'sent_at' => $lead->quote_delivery['at'] ?? null,
            'sent_email' => $lead->quote_delivery['email'] ?? null,
            'sent_total_cents' => $lead->quote_delivery['pricing']['total_cents']
                ?? ($lead->quote_delivery !== null ? ($lead->quote_details['instant']['option']['total_cents'] ?? null) : null),
        ];
    }

    private function vatRateBp(): int
    {
        return $this->rates->chargesVat() ? $this->rates->vatRateBp() : 0;
    }

    private function privatePayload(array $data): JsonResponse
    {
        return $this->payload($data)->header('Cache-Control', 'private, no-store');
    }
}
