<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Marketing\Models\MarketingLead;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class QuotationEmail
{
    private const INSTRUCTION = <<<'PROMPT'
        Write a professional logistics quotation email in clear, warm English. Return a JSON object
        with exactly three plain text strings named subject, caption and body.
        Subject names the service and quotation in sentence case, up to 60 characters.
        Caption is a four to eight word headline above the greeting about what the customer
        can review, such as "Shipment costs and service terms". Avoid repeating the subject.
        Body is two short paragraphs separated by a blank line, 35 to 55 words total. Thank the
        customer and introduce the attached quotation PDF in the first paragraph. In the second,
        invite them to reply with questions, changes or a preferred pickup date. Use the word
        "reply". If revised, say the quotation is updated. Avoid "please find attached" and filler.
        The system adds the greeting, sender, reference, amounts, validity and signature.
        Do not include those, placeholders, formatting, URLs, numbers, payment instructions,
        discounts, promises, deadlines or claims of a confirmed booking. Avoid sales slogans.
        PROMPT;

    public function __construct(private MarketingGenerator $generator, private Tenant $tenant) {}

    public function compose(MarketingLead $lead, array $fields): array
    {
        // Only these fixed service names and a revision flag may leave the application.
        $service = match ($fields['Service'] ?? null) {
            'Air Freight', 'Land Freight', 'Sea Freight', 'Trucking' => $fields['Service'],
            default => 'Freight',
        };
        $revised = isset($lead->quote_delivery['revision']);
        $copy = $this->generate($service, $revised);
        $company = $this->tenant->company();
        $contact = MarketingContact::forCompany($company);
        $pricing = $lead->quote_pricing;
        $reference = Str::squish((string) $lead->reference);
        $name = Str::squish((string) $lead->contact_name);

        return [
            'source' => $copy ? 'ai' : 'template',
            'subject' => ($copy['subject'] ?? (($revised ? 'Updated ' : '').$service.' quotation')).' | '.$reference,
            'caption' => $copy['caption'] ?? ($revised ? 'Your revised quotation is ready' : 'Your shipment costs and service terms'),
            'body' => $copy['body'] ?? 'Thank you for your inquiry. We’ve attached '.($revised ? 'the revised' : 'your')
                ." quotation for review. The PDF details the charges and service terms for your shipment.\n\n"
                .'Please reply with any questions or changes. If you’d like to proceed, let us know your preferred pickup date so we can check availability.',
            'greeting' => $name === '' ? 'Hello,' : "Dear {$name},",
            'company' => $company?->name ?: MarketingBrand::NAME,
            'contact' => $contact['email'] ?? $company?->contact_email,
            'service' => $service,
            'reference' => $reference,
            'total' => '₱'.number_format($pricing['total_cents'] / 100, 2),
            'validUntil' => empty($pricing['valid_until']) ? null : Carbon::parse($pricing['valid_until'])->format('j F Y'),
        ];
    }

    private function generate(string $service, bool $revised): ?array
    {
        $settings = AssistantSetting::query()->first();
        if (! $this->generator->configured($settings)) {
            return null;
        }

        try {
            $draft = $this->generator->request($settings, self::INSTRUCTION, compact('service', 'revised'), tokens: 650, timeout: 12);
        } catch (HttpException|ValidationException) {
            Log::warning('Quotation email generation unavailable. Using the standard message.', ['provider' => $settings->llm_provider]);

            return null;
        }

        foreach (['subject' => 75, 'caption' => 90, 'body' => 550] as $field => $limit) {
            $value = $draft[$field] ?? null;
            if (! is_string($value) || blank($value) || mb_strlen($value) > $limit
                || ($field !== 'body' && preg_match('/\R/u', $value))
                || preg_match('/[^\p{L}\p{M} \n.,!?\'’“”"()&–—-]|\w\.\w|\b(?:payment|deposit|guaranteed|confirmed|discount|bank|transfer|password)\b/iu', $value)) {
                return null;
            }
            $draft[$field] = trim($value);
        }
        if (! preg_match('/\b(?:pdf|attached|attachment)\b/i', $draft['body']) || ! preg_match('/\breply\b/i', $draft['body'])) {
            return null;
        }

        return $draft;
    }
}
