<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Controllers;

use App\Domain\Marketing\Models\MarketingDraft;
use App\Domain\Marketing\Models\MarketingLead;
use App\Domain\Marketing\Services\MarketingFacebook;
use App\Domain\Marketing\Services\MarketingLeadTracking;
use App\Domain\Marketing\Services\WebsiteQuoteDocument;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MarketingLeadController extends ApiController
{
    public function all(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'channel' => ['sometimes', 'in:website,messenger,manual'],
            'attribution' => ['sometimes', 'in:attributed,unattributed'],
            'draft_id' => ['sometimes', 'ulid'],
            'status' => ['sometimes', Rule::in(MarketingLead::STATUSES)],
            'search' => ['sometimes', 'required', 'string', 'max:120'],
            'days' => ['sometimes', 'integer', 'in:7,30,90'],
        ]);
        $leads = MarketingLead::query()->with('draft:id,topic,marketing_plan_id');
        if (isset($filters['days'])) {
            $leads->where('created_at', '>=', now('Asia/Manila')->startOfDay()->subDays((int) $filters['days'] - 1)->utc());
        }
        if (isset($filters['channel'])) {
            $leads->where('channel', $filters['channel']);
        }
        if (isset($filters['draft_id'])) {
            $leads->where('marketing_draft_id', $filters['draft_id']);
        }
        if (isset($filters['status'])) {
            $leads->where('status', $filters['status']);
        }
        if (isset($filters['search'])) {
            $pattern = '%'.$filters['search'].'%';
            $leads->where(fn ($query) => $query->whereLike('contact_name', $pattern)
                ->orWhereLike('email', $pattern)
                ->orWhereLike('phone', $pattern)
                ->orWhereLike('reference', $pattern));
        }
        match ($filters['attribution'] ?? null) {
            'attributed' => $leads->whereNotNull('marketing_draft_id'),
            'unattributed' => $leads->whereNull('marketing_draft_id'),
            default => null,
        };

        $page = $leads->latest()->orderByDesc('id')->paginate($this->perPage($request));
        $rows = $page->getCollection()->map($this->leadPayload(...));

        return $this->payload($rows->all(), ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage()]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            ...$this->followUpRules(),
            'contact_name' => ['required', 'string', 'max:120'],
            'reference' => ['nullable', 'string', 'max:100'],
        ]);
        $lead = MarketingLead::query()->create([
            ...$data,
            'channel' => 'manual',
            'event_key' => bin2hex(random_bytes(32)),
        ]);

        return $this->payload($this->leadPayload($lead->refresh()->load('draft:id,topic,marketing_plan_id')))->setStatusCode(201);
    }

    public function update(Request $request, MarketingLead $lead): JsonResponse
    {
        $rules = $this->followUpRules();
        if ($lead->channel === 'manual') {
            $rules['contact_name'] = ['sometimes', 'required', 'string', 'max:120'];
            $rules['reference'] = ['nullable', 'string', 'max:100'];
        }
        $lead->update($request->validate($rules));

        return $this->payload($this->leadPayload($lead->load('draft:id,topic,marketing_plan_id')));
    }

    private function followUpRules(): array
    {
        return [
            'contact_name' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email:rfc', 'max:254'],
            'phone' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'status' => ['sometimes', Rule::in(MarketingLead::STATUSES)],
        ];
    }

    private function leadPayload(MarketingLead $lead): array
    {
        return [
            ...$lead->toArray(),
            'status' => $lead->status,
            'contact_name' => $lead->contact_name,
            'email' => $lead->email,
            'phone' => $lead->phone,
            'notes' => $lead->notes,
            'source' => $lead->draft === null ? null : [
                'id' => $lead->draft->id,
                'topic' => $lead->draft->topic,
                'plan_id' => $lead->draft->marketing_plan_id,
            ],
        ];
    }

    public function index(Request $request, MarketingDraft $draft): JsonResponse
    {
        $page = $draft->leads()->latest()->orderByDesc('id')->paginate($this->perPage($request));

        return $this->payload($page->items(), ['total' => $page->total(), 'page' => $page->currentPage(), 'last_page' => $page->lastPage()]);
    }

    public function quote(Request $request, Tenant $tenant, MarketingLeadTracking $tracking): JsonResponse
    {
        $this->authorizeWebsite($request);
        $input = $request->validate([
            'quote_reference' => ['required', 'string', 'max:100'],
            'utm_content' => ['nullable', 'string', 'max:100'],
            'website_form' => ['sometimes', 'in:quote,contact'],
            'quote_details' => ['exclude_unless:website_form,quote', 'sometimes', 'array:fields,estimate_cents,truck_size_id,route_pricing'],
            'quote_details.truck_size_id' => ['required_with:quote_details.route_pricing', 'ulid'],
            'quote_details.route_pricing' => ['sometimes', 'required', 'array:lines,vat_cents'],
            'quote_details.route_pricing.lines' => ['required_with:quote_details.route_pricing', 'array', 'list', 'min:1', 'max:4'],
            'quote_details.route_pricing.lines.*' => ['array:label,cents'],
            'quote_details.route_pricing.lines.*.label' => ['required', 'string', 'max:100'],
            'quote_details.route_pricing.lines.*.cents' => ['required', 'integer', 'between:0,99999999999'],
            'quote_details.route_pricing.vat_cents' => ['required_with:quote_details.route_pricing', 'integer', 'min:0', 'lte:quote_details.estimate_cents'],
            'quote_details.fields' => ['required_with:quote_details', 'array:'.implode(',', WebsiteQuoteDocument::REQUEST_FIELDS)],
            'quote_details.fields.*' => ['nullable', 'string', 'max:16000'],
            'quote_details.estimate_cents' => ['nullable', 'integer', 'min:0', 'max:99999999999'],
            'contact_name' => ['nullable', 'string', 'max:120'],
            'email' => ['nullable', 'email:rfc', 'max:254'],
            'phone' => ['nullable', 'string', 'max:40'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $pricing = $input['quote_details']['route_pricing'] ?? null;
        if ($pricing !== null) {
            abort_unless(isset($input['quote_details']['estimate_cents'])
                && array_sum(array_column($pricing['lines'], 'cents')) === (int) $input['quote_details']['estimate_cents'],
                422, 'Route charges must match the estimate.');
        }
        $company = $this->company();

        return $tenant->use($company, function () use ($tenant, $tracking, $input): JsonResponse {
            abort_unless($tenant->company()?->isActive(), 404);
            $lead = $tracking->quote($input['quote_reference'], $input['utm_content'] ?? null,
                Arr::only($input, ['website_form', 'contact_name', 'email', 'phone', 'notes', 'quote_details']));

            return $this->payload(['id' => $lead->id, 'attributed' => $lead->marketing_draft_id !== null]);
        });
    }

    public function websiteActivity(Request $request, Tenant $tenant): Response
    {
        $this->authorizeWebsite($request);
        $input = $request->validate([
            'event' => ['required', 'in:view,quote_click,contact_click,phone_click,email_click,messenger_click'],
            'path' => ['required', 'in:/,/about,/team,/services,/quote,/contact,/privacy'],
        ]);
        $company = $this->company();
        $tenant->use($company, function () use ($tenant, $company, $input): void {
            abort_unless($tenant->company()?->isActive(), 404);
            $bucket = [
                'company_id' => $company,
                'activity_date' => now('Asia/Manila')->toDateString(),
                ...$input,
            ];
            DB::table('marketing_website_activity')->insertOrIgnore($bucket);
            DB::table('marketing_website_activity')->where($bucket)->increment('total');
        });

        return response()->noContent();
    }

    private function authorizeWebsite(Request $request): void
    {
        $secret = (string) config('services.marketing.quote_webhook_token');
        abort_unless($secret !== '' && hash_equals($secret, (string) $request->bearerToken()), 403);
    }

    public function verifyMessenger(Request $request): Response
    {
        $secret = (string) config('services.marketing.messenger_verify_token');
        $mode = $request->query('hub_mode', $request->query('hub.mode'));
        $check = $request->query('hub_verify_token', $request->query('hub.verify_token'));
        $challenge = $request->query('hub_challenge', $request->query('hub.challenge'));
        abort_unless($mode === 'subscribe' && is_string($check) && $secret !== '' && hash_equals($secret, $check)
            && is_string($challenge), 403);

        return response($challenge)->header('Content-Type', 'text/plain');
    }

    public function messenger(Request $request, Tenant $tenant, MarketingFacebook $facebook, MarketingLeadTracking $tracking): JsonResponse
    {
        $secret = (string) config('services.marketing.messenger_app_secret');
        $signature = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);
        abort_unless($secret !== '' && hash_equals($signature, (string) $request->header('X-Hub-Signature-256')), 403);
        $company = $this->company();
        if ($request->input('object') !== 'page') {
            return $this->payload(['received' => true]);
        }

        $tenant->use($company, function () use ($tenant, $company, $facebook, $tracking, $request): void {
            abort_unless($tenant->company()?->isActive(), 404);
            $page = $facebook->configurationFor($company)['page_id'];
            if ($page === null) {
                return;
            }

            foreach ((array) $request->input('entry') as $entry) {
                if (($entry['id'] ?? null) !== $page) {
                    continue;
                }
                foreach ((array) ($entry['messaging'] ?? []) as $event) {
                    if (is_array($event)) {
                        $tracking->messenger($company, $page, $event);
                    }
                }
            }
        });

        return $this->payload(['received' => true]);
    }

    private function company(): string
    {
        $company = config('services.marketing.leads_company_id');
        abort_unless(is_string($company) && $company !== '', 404);

        return $company;
    }
}
