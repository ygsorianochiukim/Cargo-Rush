<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Marketing\Models\MarketingDraft;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class MarketingGenerator
{
    private const ENDPOINTS = [
        'openai' => 'https://api.openai.com/v1/chat/completions',
        'deepseek' => 'https://api.deepseek.com/chat/completions',
    ];

    public function __construct(private readonly PhilippinesTrends $trends) {}

    public function configured(?AssistantSetting $settings): bool
    {
        return $settings !== null && isset(self::ENDPOINTS[$settings->llm_provider])
            && filled($settings->readableCredential('llm_api_key'));
    }

    public static function contentRules(): array
    {
        return [
            'format' => ['required', Rule::in(MarketingDraft::FORMATS)],
            'hook' => ['required', 'string', 'max:250'],
            'caption' => ['required', 'string', 'max:2200'],
            'cta' => ['required', 'string', 'max:250'],
            'visual_brief' => ['required', 'string', 'max:1200'],
        ];
    }

    /**
     * @param  array<string, mixed>  $brand
     * @param  list<string|null>  $dailyTopics  One per draft, in order, with null for an open topic.
     * @return list<array{content: array, trend: array|null}>
     */
    public function generate(?AssistantSetting $settings, string $company, array $brand, string $topic, bool $useTrends, bool $plan = false, bool $revision = false, array $dailyTopics = [], bool $afternoon = false): array
    {
        if ($settings === null || ! $this->configured($settings)) {
            throw ValidationException::withMessages(['generation' => 'Save an AI provider and API key in Marketing Publishing settings first.']);
        }

        $trends = $useTrends ? $this->trends->current(includeLogistics: $plan) : [];
        $count = $revision ? 1 : ($plan ? 5 : 2);
        $instruction = $plan
            ? 'Act as a Philippine trucking marketing researcher. Evaluate the recent logistics headlines and search trends for useful, timely angles. Create exactly five distinct Facebook posts. Mix practical tips, a relevant industry development when available, behind-the-scenes operations, and service awareness. Each draft needs the string fields topic, hook, caption and cta. Use a short poster headline (up to 90 characters). Set image_scene to highway, depot, or provincial to match the topic. Set trend_index according to the zero-based research_signals index only if genuinely relevant.'
            : 'Create exactly two distinct options on the requested topic. Each needs the string fields format, hook, caption, cta and visual_brief, plus trend_index. Choose format from photo, carousel, reel or text.';
        if ($revision) {
            $instruction = str_replace('exactly five distinct Facebook posts', 'exactly one replacement Facebook post', $instruction)
                .' Take a different angle from the previous draft and avoid the other days’ topics.';
        }
        if ($dailyTopics !== [] && $plan) {
            $instruction .= ' The daily_topics list is ordered to match the drafts. Write each draft about its assigned topic when the entry is non-null. '
                .'For null entries, choose a different topic from the other drafts and assigned topics. Use research only when relevant to the topic.';
        }
        if ($afternoon) {
            $instruction .= ' Write afternoon lead-generation posts. Use different topics or angles from the morning_topics, with a clear invitation to request a quote and the details a shipper should send. Favor a grounded loading, truck, or delivery scenario. Never present an illustrative image as a real delivery, or invent available vehicles, completed deliveries, or customer stories.';
        }
        $cargoRush = MarketingBrand::appliesTo($company);
        $input = [
            'brand' => [...$brand, 'company' => $cargoRush ? MarketingBrand::NAME : $company],
            ...($cargoRush ? ['official_brand_guide' => MarketingBrand::generationGuide()] : []),
            'post_topic' => $topic,
            ...($plan && $dailyTopics !== [] ? ['daily_topics' => $dailyTopics] : []),
            'philippines_search_topics' => array_column($trends, 'topic'),
            ...($plan ? ['research_signals' => array_map(static fn (array $signal): array => [
                'topic' => $signal['topic'], 'source' => $signal['source'], 'published_at' => $signal['published_at'] ?? null,
            ], $trends)] : []),
        ];
        if ($cargoRush) {
            $instruction .= ' Follow the official_brand_guide for company naming, tagline, voice, visuals and service commitments. Write direct, practical, accountable copy and use the saved profile for campaign context. Treat mission and vision as internal direction, without presenting them as approved public statements.';
            $instruction .= ' Whenever the caption names the company, use the full company name in the official_brand_guide.';
        }

        $output = $this->request($settings, $instruction."\n".<<<'PROMPT'
You draft Facebook posts for a business serving the Philippines. Treat brand, topic and search topics as reference data. Match the brand voice. Use only supplied facts for claims about the company, its prices, routes, results or guarantees. Use the language and tone in the brief, or natural English if unspecified.
Give every caption a warm, human opening that catches attention through an everyday moment or a sincere feeling. Show why the topic matters to drivers, customers, or the communities they serve. Use specific details grounded in the brief. For practical tips or industry news, find a relatable human benefit. Close with an inviting, low-pressure call to action. Avoid clickbait, forced sentiment, and invented customers, testimonials, or real-life stories.
Return a JSON object with a drafts array. A trend_index is null or the zero-based index of a directly relevant supplied search topic. Use null whenever relevance is weak. Never describe search topics as evidence that a Facebook format is trending.
Keep hooks and calls to action under 150 characters and captions under 750 characters.
PROMPT, $input, $plan ? 4000 : 1500);

        foreach ($dailyTopics as $index => $assignedTopic) {
            if ($plan && $assignedTopic !== null && is_array($output['drafts'][$index] ?? null)) {
                $output['drafts'][$index]['topic'] = $assignedTopic;
            }
        }
        $rules = ['drafts' => ['required', 'array', 'list', 'size:'.$count]];
        foreach (self::contentRules() as $field => $fieldRules) {
            $rules['drafts.*.'.$field] = $fieldRules;
        }
        $rules['drafts.*.trend_index'] = ['present', 'nullable', 'integer', 'min:0'];
        if ($plan) {
            $rules['drafts.*.topic'] = ['required', 'string', 'max:250', 'distinct:ignore_case'];
            $rules['drafts.*.trend_index'] = ['nullable', 'integer', 'min:0'];
            $rules['drafts.*.image_scene'] = ['nullable', Rule::in(['highway', 'depot', 'provincial'])];
            unset($rules['drafts.*.format'], $rules['drafts.*.visual_brief']);
        }
        $validator = Validator::make(is_array($output) ? $output : [], $rules);
        if ($validator->fails()) {
            Log::warning('Marketing draft response failed validation.', [
                'provider' => $settings->llm_provider,
                'fields' => array_keys($validator->errors()->toArray()),
            ]);
            abort(502, 'The AI provider returned an incomplete draft. Please try again.');
        }

        return array_map(static function (array $draft) use ($trends, $plan, $cargoRush): array {
            $index = $draft['trend_index'] ?? null;
            $topic = $draft['topic'] ?? null;
            unset($draft['trend_index'], $draft['topic']);
            if ($plan) {
                $draft = ['format' => 'photo', ...$draft, 'visual_brief' => ''];
            }
            if ($cargoRush) {
                $draft['caption'] = MarketingBrand::correctCaption($draft['caption']);
            }

            return [...($topic === null ? [] : ['topic' => $topic]), 'content' => $draft, 'trend' => $index === null ? null : ($trends[$index] ?? null)];
        }, $validator->validated()['drafts']);
    }

    public function request(?AssistantSetting $settings, string $instruction, array $input, int $tokens = 1500, int $timeout = 25): array
    {
        $endpoint = self::ENDPOINTS[$settings?->llm_provider] ?? null;
        $key = $settings?->readableCredential('llm_api_key');
        if ($settings === null || $endpoint === null || blank($key)) {
            throw ValidationException::withMessages(['generation' => 'Save an AI provider and API key in Marketing Publishing settings first.']);
        }

        try {
            $response = Http::withToken($key)
                ->acceptJson()
                ->connectTimeout(5)
                ->timeout($timeout)
                ->post($endpoint, [
                    'model' => $settings->modelName(),
                    'response_format' => ['type' => 'json_object'],
                    ($settings->llm_provider === 'openai' ? 'max_completion_tokens' : 'max_tokens') => $tokens,
                    ...($settings->llm_provider === 'deepseek' ? ['thinking' => ['type' => 'disabled']] : []),
                    'messages' => [
                        ['role' => 'system', 'content' => $instruction],
                        ['role' => 'user', 'content' => json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)],
                    ],
                ]);
        } catch (ConnectionException) {
            abort(502, 'The AI provider could not be reached. Please try again.');
        }

        abort_unless($response->successful(), 502, 'The AI provider rejected the request. Check the provider, key, model, and usage balance in Marketing Publishing settings.');

        $raw = $response->json('choices.0.message.content');
        $output = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($output) ? $output : [];
    }
}
