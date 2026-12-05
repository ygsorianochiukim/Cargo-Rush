<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Controllers;

use App\Domain\Marketing\Models\MarketingProspect;
use App\Domain\Marketing\Services\GmailSentHistory;
use App\Domain\Marketing\Services\GooglePlacesProspecting;
use App\Domain\Marketing\Services\MarketingContact;
use App\Domain\Marketing\Services\MarketingProspecting;
use App\Domain\Marketing\Services\OpenBusinessDirectory;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class MarketingProspectController extends ApiController
{
    public function index(Request $request, Tenant $tenant, GmailSentHistory $gmail): JsonResponse
    {
        $enabled = $this->enabled($tenant);
        $braveReady = $enabled && filled(config('services.marketing.brave_search_key'));
        $page = $enabled ? MarketingProspect::query()->latest()->latest('id')->paginate($this->perPage($request)) : null;

        return $this->payload([
            'enabled' => $enabled,
            'search_ready' => $braveReady,
            'search_providers' => [
                'brave' => $braveReady,
                'google' => $enabled && filled(config('services.marketing.google_places_key')),
                'directory' => $enabled,
            ],
            'mailbox_ready' => $enabled && $gmail->enabled(),
            'email_ready' => $enabled && $this->mailer() !== null,
            'prospects' => $page?->items() ?? [],
        ], ['page' => $page?->currentPage() ?? 1, 'last_page' => $page?->lastPage() ?? 1]);
    }

    public function search(Request $request, Tenant $tenant, MarketingProspecting $agent, GooglePlacesProspecting $google, OpenBusinessDirectory $directory): JsonResponse
    {
        abort_unless($this->enabled($tenant), 403);
        $input = $request->validate([
            ...$this->criteriaRules(),
            'provider' => ['sometimes', 'required', Rule::in(['brave', 'google', 'directory'])],
        ]);

        $provider = $input['provider'] ?? 'brave';
        if ($provider === 'google') {
            return $this->payload($google->search($input['sector'], $input['region']))
                ->header('Cache-Control', 'private, no-store');
        }

        $results = $provider === 'directory'
            ? $directory->search($input['sector'], $input['region'])
            : $agent->search($input['sector'], $input['region']);
        $saved = MarketingProspect::query()
            ->whereIn('domain', array_values(array_unique(array_filter(array_column($results, 'domain')))))
            ->get(['id', 'domain', 'status', 'sent_at'])->keyBy('domain');

        return $this->payload(array_map(function (array $listing) use ($saved): array {
            $prospect = $listing['domain'] ? $saved->get($listing['domain']) : null;

            return [...$listing, 'outreach' => $prospect?->only(['id', 'status', 'sent_at'])];
        }, $results));
    }

    public function store(Request $request, Tenant $tenant, MarketingProspecting $agent): JsonResponse
    {
        abort_unless($this->enabled($tenant), 403);
        $input = $request->validate([
            ...$this->criteriaRules(),
            'source_url' => ['required', 'url:https', 'max:1000'],
            'name' => ['required', 'string', 'max:160', 'not_regex:/[\r\n]/'],
            'email' => ['nullable', 'email:rfc', 'max:254'],
        ]);
        $domain = $agent->domain($input['source_url']);
        if ($domain === null) {
            throw ValidationException::withMessages(['source_url' => 'Use the official business website.']);
        }
        $this->validateEmail($agent, $input['email'] ?? null, $domain);
        $name = $input['name'];
        $region = $input['region'];
        $prospect = MarketingProspect::query()->firstOrCreate(['domain' => $domain], [
            ...$input,
            'subject' => Str::limit('Freight support for '.$name, 150, ''),
            'body' => "Hello {$name} team,\n\n"
                .'I’m reaching out from Cargo Rush Logistics. We’re based in Cagayan de Oro and help businesses with freight and trucking across Mindanao. '
                ."If your team coordinates shipments in or around {$region}, we’d be glad to quote a route or discuss recurring deliveries.\n\n"
                .'Would it be helpful if I sent a quote for an upcoming shipment?',
        ]);

        return $this->payload($prospect->toArray())->setStatusCode($prospect->wasRecentlyCreated ? 201 : 200);
    }

    public function update(Request $request, Tenant $tenant, MarketingProspect $prospect, MarketingProspecting $agent): JsonResponse
    {
        abort_unless($this->enabled($tenant), 403);
        $message = $this->message($request, $prospect, $agent);
        $updated = MarketingProspect::query()->whereKey($prospect->id)->where('status', 'draft')->update($message);
        abort_unless($updated, 409, 'Only unsent drafts can be edited.');

        return $this->payload($prospect->refresh()->toArray());
    }

    public function suppress(Tenant $tenant, MarketingProspect $prospect): JsonResponse
    {
        abort_unless($this->enabled($tenant), 403);
        $updated = MarketingProspect::query()->whereKey($prospect->id)->where('status', '!=', 'sending')
            ->update(['status' => 'suppressed']);
        abort_unless($updated, 409, 'An email is being sent to this business.');

        return $this->payload($prospect->refresh()->toArray());
    }

    public function checkSent(Tenant $tenant, MarketingProspect $prospect, GmailSentHistory $gmail): JsonResponse
    {
        abort_unless($this->enabled($tenant), 403);
        abort_unless($gmail->enabled(), 503, 'Connect the Cargo Rush Gmail mailbox to check messages sent outside Prospecting.');
        abort_if($prospect->email === null, 422, 'Save a published company inbox before checking Gmail Sent.');
        $found = $prospect->sent_at !== null || $this->checkMailbox($tenant, $prospect, $prospect->email, $gmail);

        return $this->payload(['found' => $found, 'prospect' => $prospect->refresh()->toArray()]);
    }

    public function send(Request $request, Tenant $tenant, MarketingProspect $prospect, MarketingProspecting $agent, GmailSentHistory $gmail): JsonResponse
    {
        abort_unless($this->enabled($tenant), 403);
        $mailer = $this->mailer();
        abort_if($mailer === null, 503, 'Outreach needs a configured delivery mailer.');
        $request->validate(['approved' => ['required', 'accepted'], 'email' => ['required']]);
        $message = $this->message($request, $prospect, $agent);
        abort_unless($prospect->status === 'draft', 409, 'This prospect has already been processed or another send is in progress.');
        if ($gmail->enabled() && $this->checkMailbox($tenant, $prospect, $message['email'], $gmail)) {
            abort(409, 'Gmail Sent already contains a message to this company inbox.');
        }
        $claimed = Cache::lock('marketing-outreach:'.$tenant->id(), 10)->get(function () use ($prospect, $message): bool {
            $attempts = MarketingProspect::query()->where('attempted_at', '>=', now()->subDay())->count();
            abort_if($attempts >= 20, 429, 'The company reached its daily outreach limit.');

            return (bool) MarketingProspect::query()->whereKey($prospect->id)->where('status', 'draft')
                ->update([...$message, 'status' => 'sending', 'attempted_at' => now()]);
        });
        abort_unless($claimed, 409, 'This prospect has already been processed or another send is in progress.');

        $contact = MarketingContact::forCompany($tenant->company());
        $body = $message['body']."\n\nCargo Rush Logistics\n".$contact['address']."\n".$contact['mobile']."\n".$contact['website']
            ."\n\nIf you’d prefer not to receive further emails, reply with “unsubscribe”.";
        try {
            $sent = Mail::mailer($mailer)->raw($body, fn (Message $mail) => $mail
                ->to($message['email'])->replyTo($contact['email'])->subject($message['subject']));
            if ($sent === null) {
                throw new RuntimeException('Mail delivery was not confirmed.');
            }
        } catch (Throwable) {
            $prospect->forceFill(['status' => 'delivery_unknown'])->saveOrFail();
            Log::warning('Marketing outreach delivery could not be confirmed.', ['prospect_id' => $prospect->id]);

            abort(502, 'Delivery could not be confirmed. Check your mail provider before trying another route.');
        }
        $prospect->forceFill(['status' => 'sent', 'sent_at' => now()])->saveOrFail();

        return $this->payload($prospect->refresh()->toArray());
    }

    private function enabled(Tenant $tenant): bool
    {
        return $tenant->id() !== null && $tenant->id() === config('services.marketing.outreach_company_id')
            && MarketingContact::forCompany($tenant->company()) !== null;
    }

    private function checkMailbox(Tenant $tenant, MarketingProspect $prospect, string $email, GmailSentHistory $gmail): bool
    {
        $contact = MarketingContact::forCompany($tenant->company());
        $sentAt = $gmail->lastSentTo($email, $contact['email']);
        if ($sentAt === null) {
            return false;
        }

        MarketingProspect::query()->whereKey($prospect->id)->whereNull('sent_at')
            ->whereIn('status', ['draft', 'delivery_unknown'])
            ->update(['email' => $email, 'status' => 'sent', 'sent_at' => $sentAt]);

        return true;
    }

    private function mailer(): ?string
    {
        $name = config('services.marketing.outreach_mailer');

        return is_string($name) && in_array(config('mail.mailers.'.$name.'.transport'), ['smtp', 'ses', 'postmark', 'resend'], true)
            ? $name : null;
    }

    private function criteriaRules(): array
    {
        return [
            'sector' => ['required', 'string', 'min:2', 'max:80', 'not_regex:/[\r\n]/'],
            'region' => ['required', 'string', 'min:2', 'max:80', 'not_regex:/[\r\n]/'],
        ];
    }

    private function message(Request $request, MarketingProspect $prospect, MarketingProspecting $agent): array
    {
        $message = $request->validate([
            'email' => ['present', 'nullable', 'email:rfc', 'max:254'],
            'subject' => ['required', 'string', 'max:150', 'not_regex:/[\r\n]/'],
            'body' => ['required', 'string', 'max:3000'],
        ]);
        $this->validateEmail($agent, $message['email'], $prospect->domain);

        return $message;
    }

    private function validateEmail(MarketingProspecting $agent, ?string $email, string $domain): void
    {
        if ($email !== null && ! $agent->isBusinessEmail($email, $domain)) {
            throw ValidationException::withMessages(['email' => 'Use a published company inbox on '.$domain.'.']);
        }
    }
}
