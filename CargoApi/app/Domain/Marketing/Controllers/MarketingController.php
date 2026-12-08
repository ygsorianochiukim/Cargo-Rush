<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Controllers;

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Identity\Models\Position;
use App\Domain\Marketing\Models\MarketingDraft;
use App\Domain\Marketing\Models\MarketingLead;
use App\Domain\Marketing\Models\MarketingPlan;
use App\Domain\Marketing\Models\MarketingProfile;
use App\Domain\Marketing\Services\MarketingBrand;
use App\Domain\Marketing\Services\MarketingContact;
use App\Domain\Marketing\Services\MarketingFacebook;
use App\Domain\Marketing\Services\MarketingGenerator;
use App\Domain\Marketing\Services\MarketingImages;
use App\Domain\Shared\Enums\PayBasis;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class MarketingController extends ApiController
{
    public function __construct(private readonly MarketingGenerator $generator) {}

    public function index(Request $request, Tenant $tenant, MarketingFacebook $facebook): JsonResponse
    {
        $drafts = MarketingDraft::query()->whereNull('marketing_plan_id')->whereNull('archived_at');
        match ($request->query('kind')) {
            'hiring' => $drafts->whereNotNull('content->hiring'),
            'marketing' => $drafts->whereNull('content->hiring'),
            default => $drafts,
        };

        $publishing = $request->query('kind') === 'hiring' ? $facebook->configurationFor($tenant->id()) : null;

        return $this->payload([
            'company_name' => $tenant->company()?->name,
            'contact' => MarketingContact::forCompany($tenant->company()),
            'brand' => MarketingProfile::query()->first()?->brand,
            'brand_guide' => MarketingBrand::appliesTo($tenant->company()?->name) ? MarketingBrand::profile() : null,
            'ai_configured' => $this->generator->configured(AssistantSetting::query()->first()),
            'hiring_graphics_available' => app(MarketingImages::class)->available(),
            'hiring_facebook_page' => $publishing !== null && $facebook->pageConfigured($publishing) ? $publishing['page_id'] : null,
            'hiring_visuals' => MarketingImages::HIRING_VISUALS,
            'hiring_positions' => Position::query()->active()->orderBy('name')
                ->get(['id', 'name', 'job_description', 'qualifications'])->map->hiringDetails(),
            'drafts' => $drafts->latest('updated_at')->latest('id')->limit(25)->get()->all(),
        ]);
    }

    public function hiringArchive(Request $request): JsonResponse
    {
        $page = MarketingDraft::query()->whereNull('marketing_plan_id')
            ->whereNotNull('content->hiring')->whereNotNull('archived_at')
            ->latest('archived_at')->latest('id')->paginate($this->perPage($request));

        return $this->payload($page->items(), [
            'page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
        ]);
    }

    public function updateHiringArchive(Request $request, MarketingDraft $draft): JsonResponse
    {
        abort_unless($draft->marketing_plan_id === null && isset($draft->content['hiring']), 404);
        $request->validate(['archived' => ['required', 'boolean']]);
        $archived = $request->boolean('archived');
        $current = DB::transaction(function () use ($draft, $archived): MarketingDraft {
            $current = MarketingDraft::query()->lockForUpdate()->findOrFail($draft->id);
            abort_if($current->review_status === 'publishing', 409, 'Wait for this Facebook post to finish before archiving it.');
            if ($archived !== ($current->archived_at !== null)) {
                $current->forceFill(['archived_at' => $archived ? now() : null])->saveOrFail();
            }

            return $current;
        });

        return $this->payload($current->toArray());
    }

    public function overview(Tenant $tenant, MarketingFacebook $facebook): JsonResponse
    {
        $leadCounts = MarketingLead::query()
            ->selectRaw('channel, COUNT(*) as total, SUM(CASE WHEN marketing_draft_id IS NULL THEN 1 ELSE 0 END) as unattributed, MAX(created_at) as last_received_at')
            ->groupBy('channel')
            ->withCasts(['last_received_at' => 'datetime'])
            ->get();
        $website = $leadCounts->firstWhere('channel', 'website');
        $messenger = $leadCounts->firstWhere('channel', 'messenger');
        $company = $tenant->id();
        $intakeCompany = $company !== null && $company === config('services.marketing.leads_company_id');
        $engagement = MarketingDraft::publishedEngagement();

        return $this->payload([
            'engagement' => $engagement,
            'leads' => [
                'total' => (int) $leadCounts->sum('total'),
                'website' => (int) $website?->total,
                'messenger' => (int) $messenger?->total,
                'unattributed' => (int) $leadCounts->sum('unattributed'),
            ],
            'lead_intake' => [
                'website' => [
                    'configured' => $intakeCompany && filled(config('services.marketing.quote_webhook_token')),
                    'last_received_at' => $website?->last_received_at?->toISOString(),
                ],
                'messenger' => [
                    'configured' => $intakeCompany
                        && filled(config('services.marketing.messenger_app_secret'))
                        && filled(config('services.marketing.messenger_verify_token'))
                        && filled($facebook->configurationFor($company)['page_id']),
                    'last_received_at' => $messenger?->last_received_at?->toISOString(),
                ],
            ],
            'plans' => MarketingPlan::query()->count(),
            'single_drafts' => MarketingDraft::query()->whereNull('marketing_plan_id')->whereNull('archived_at')->count(),
            'scheduled_posts' => MarketingDraft::query()->where('review_status', 'scheduled')->count(),
            'published_posts' => $engagement['published_posts'],
            'recent_plans' => MarketingPlan::query()->latest()->latest('id')->limit(5)->get(),
        ]);
    }

    public function updateBrand(Request $request): JsonResponse
    {
        $brand = $request->validate([
            'mission' => ['required', 'string', 'max:1000'],
            'vision' => ['required', 'string', 'max:1000'],
            'voice' => ['required', 'string', 'max:500'],
            'audience' => ['required', 'string', 'max:500'],
            'guidelines' => ['nullable', 'string', 'max:1500'],
        ]);

        $profile = MarketingProfile::query()->updateOrCreate([], ['brand' => $brand]);

        return $this->payload($profile->brand);
    }

    public function truckLogo(Tenant $tenant): BinaryFileResponse
    {
        abort_unless(MarketingBrand::appliesTo($tenant->company()?->name), 404);

        return response()->file(resource_path(MarketingBrand::TRUCK_LOGO), ['Content-Type' => 'image/png']);
    }

    public function generate(Request $request, Tenant $tenant): JsonResponse
    {
        $input = $request->validate([
            'topic' => ['required', 'string', 'max:500'],
            'use_trends' => ['sometimes', 'boolean'],
        ]);
        $brand = MarketingProfile::query()->first()?->brand;
        if ($brand === null) {
            throw ValidationException::withMessages(['brand' => 'Save your brand profile before generating a post.']);
        }

        $drafts = $this->generator->generate(
            AssistantSetting::query()->first(),
            $tenant->company()->name,
            $brand,
            $input['topic'],
            $input['use_trends'] ?? true,
        );

        $saved = DB::transaction(fn () => array_map(
            fn (array $draft) => MarketingDraft::query()->create(['topic' => $input['topic'], ...$draft]),
            $drafts,
        ));

        return $this->payload($saved)->setStatusCode(201);
    }

    public function updateDraft(Request $request, MarketingDraft $draft): JsonResponse
    {
        abort_if($draft->marketing_plan_id !== null, 409, 'Five-day plan drafts are fixed for review.');

        $rules = MarketingGenerator::contentRules();
        if (isset($draft->content['hiring'])) {
            $rules['caption'] = ['required', 'string', 'max:3500'];
        }
        $content = $request->validate($rules);
        if (isset($draft->content['hiring'])) {
            $content['hiring'] = $draft->content['hiring'];
        }
        $request->validate([
            'image' => ['sometimes', 'required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'],
            'remove_image' => ['sometimes', 'boolean'],
        ]);

        $file = $request->file('image');
        $remove = $request->boolean('remove_image');
        $path = $file?->store('marketing/'.$draft->company_id, 'local');
        abort_if($path === false, 503, 'The image could not be stored. Please try again.');
        $disk = Storage::disk('local');

        try {
            [$draft, $previous] = DB::transaction(function () use ($draft, $content, $path, $remove): array {
                $current = MarketingDraft::query()->lockForUpdate()->findOrFail($draft->id);
                abort_if($current->archived_at !== null, 409, 'Restore this hiring draft before editing it.');
                abort_if(isset($current->content['hiring']) && $current->review_status !== null, 409,
                    'This hiring draft is locked for Facebook publishing.');
                $replaceImage = $path !== null || $remove;
                $previous = $replaceImage ? $current->image_path : null;
                $current->content = $content;
                if ($replaceImage) {
                    $current->image_path = $path;
                }
                $current->save();

                return [$current, $previous];
            });
        } catch (Throwable $error) {
            if ($path !== null) {
                $disk->delete($path);
            }

            throw $error;
        }

        if ($previous !== null) {
            $disk->delete($previous);
        }

        return $this->payload($draft->toArray());
    }

    public function publishHiring(Request $request, MarketingDraft $draft, MarketingFacebook $facebook): JsonResponse
    {
        abort_unless($draft->marketing_plan_id === null && isset($draft->content['hiring']), 404);
        abort_if($draft->archived_at !== null, 409, 'Restore this hiring draft before posting it.');
        $input = $request->validate(['page_id' => ['required', 'string', 'regex:/\A[0-9]{5,20}\z/']]);
        $settings = $facebook->configurationFor($draft->company_id);
        abort_unless($facebook->pageConfigured($settings) && $settings['page_id'] === $input['page_id'], 409,
            'The Facebook Page settings changed. Reload Hiring and check the destination.');

        $current = DB::transaction(function () use ($draft): MarketingDraft {
            $current = MarketingDraft::query()->lockForUpdate()->findOrFail($draft->id);
            abort_if($current->archived_at !== null, 409, 'Restore this hiring draft before posting it.');
            abort_if($current->review_status !== null || $current->facebook_post_id !== null, 409,
                'This hiring draft already has a publishing attempt. Check its status before posting.');
            abort_unless($current->image_path !== null && Storage::disk('local')->exists($current->image_path), 422,
                'Save a poster image with this draft before publishing.');
            $current->update(['review_status' => 'publishing']);

            return $current;
        });

        try {
            $id = $facebook->publish($current, $input['page_id']);
            $current->forceFill(['review_status' => 'published', 'facebook_post_id' => $id, 'published_at' => now()])->saveOrFail();
        } catch (Throwable $error) {
            report($error);
            $current->update(['review_status' => 'publish_failed']);
        }

        return $this->payload($current->toArray());
    }

    public function draftImage(MarketingDraft $draft, Tenant $tenant, MarketingImages $images): StreamedResponse
    {
        if ($draft->marketing_plan_id !== null && in_array($draft->review_status, [null, 'pending', 'scheduled'], true)
            && ($company = $tenant->company()) !== null && ($plan = $draft->plan) !== null && $images->available()) {
            $images->ensureCurrentBranding($company, $plan, $draft);
        }

        $path = $draft->image_path;
        $disk = Storage::disk('local');
        abort_unless($path !== null && $disk->exists($path), 404);

        return $disk->response($path, headers: [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function hiringDraft(Request $request, Tenant $tenant, MarketingImages $images): JsonResponse
    {
        $input = $request->validate([
            'position_id' => ['required_without:position_ids', 'prohibits:position_ids', 'ulid'],
            'position_ids' => ['required_without:position_id', 'array', 'list', 'min:1', 'max:3'],
            'position_ids.*' => ['required', 'ulid', 'distinct:ignore_case'],
            'job_title' => ['nullable', 'string', 'max:80'],
            'location' => ['required', 'string', 'max:80'],
            'schedule' => ['nullable', 'string', 'max:80'],
            'apply' => ['required', 'string', 'max:150'],
            'urgent' => ['sometimes', 'boolean'],
            'visual' => ['sometimes', 'required', 'string', Rule::in(array_keys(MarketingImages::HIRING_VISUALS))],
            'pay_basis' => ['nullable', 'required_with:pay_amount', Rule::enum(PayBasis::class)],
            'pay_amount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0.01', 'max:10000000'],
            'allowance_offered' => ['sometimes', 'boolean'],
            'allowance_amount' => ['nullable', 'prohibited_unless:allowance_offered,true', 'numeric', 'decimal:0,2', 'min:0.01', 'max:10000000'],
            'allowance_basis' => ['nullable', 'prohibited_unless:allowance_offered,true', Rule::enum(PayBasis::class)],
            'benefits' => ['nullable', 'string', 'max:350'],
        ]);
        $positionIds = $input['position_ids'] ?? [$input['position_id']];
        $positionsById = Position::query()->active()->whereKey($positionIds)->get()->keyBy('id');
        $positions = collect($positionIds)->map(fn (string $id) => $positionsById->get($id));
        if ($positions->contains(null)) {
            $field = isset($input['position_ids']) ? 'position_ids' : 'position_id';
            throw ValidationException::withMessages([$field => 'Choose active positions from your company.']);
        }
        $multiple = $positions->count() > 1;
        $position = $positions->first();

        $company = $tenant->company();
        $name = MarketingBrand::appliesTo($company->name) ? 'Cargorush Trucking Services' : $company->name;
        $compensation = $this->hiringCompensation($input);
        $jobTitle = Str::squish($input['job_title'] ?? '');
        $roleNames = $positions->pluck('name')->implode(' • ');
        $title = $jobTitle !== '' ? $jobTitle : ($multiple && mb_strlen($roleNames) > 48 ? 'Multiple openings' : $roleNames);
        $hiring = [
            'position_id' => $multiple ? null : $position->id,
            'positions' => $positions->map->hiringDetails()->all(),
            'job_title' => $jobTitle,
            'qualifications' => $multiple ? [] : ($position->qualifications ?? []),
            'location' => Str::squish($input['location']),
            'schedule' => Str::squish($input['schedule'] ?? ''),
            'apply' => Str::squish($input['apply']),
            'urgent' => $input['urgent'] ?? false,
            'visual' => $input['visual'] ?? 'worker',
            'compensation' => $compensation,
            'pay_basis' => $input['pay_basis'] ?? null,
            'pay_amount' => isset($input['pay_amount']) ? (float) $input['pay_amount'] : null,
            'allowance_offered' => $input['allowance_offered'] ?? false,
            'allowance_amount' => isset($input['allowance_amount']) ? (float) $input['allowance_amount'] : null,
            'allowance_basis' => $input['allowance_basis'] ?? null,
            'responsibilities' => $multiple ? '' : ($position->job_description ?? ''),
            'benefits' => Str::squish($input['benefits'] ?? ''),
        ];
        $heading = $hiring['urgent'] ? 'Urgent hiring' : 'We’re hiring';
        $roleSections = $multiple ? $positions->map(fn (Position $role) => implode("\n", array_filter([
            $role->name,
            $role->job_description,
            $this->qualificationLines($role->qualifications ?? []),
        ])))->all() : [];
        $caption = array_filter([
            $multiple ? "Find your next role with {$name}. We're hiring for the positions below." : "Join the team at {$name}.",
            ...$roleSections,
            $hiring['responsibilities'],
            $compensation,
            $hiring['benefits'] === '' ? '' : "Additional benefits: {$hiring['benefits']}",
            "Based in {$hiring['location']}".($hiring['schedule'] === '' ? '' : "\nHiring schedule: {$hiring['schedule']}"),
            $this->qualificationLines($hiring['qualifications']),
        ], fn (string $line): bool => $line !== '');
        $draft = new MarketingDraft([
            'topic' => $title,
            'content' => [
                'format' => 'photo',
                'hook' => "{$heading} | {$title}",
                'caption' => implode("\n\n", $caption),
                'cta' => 'Apply now: '.$hiring['apply'],
                'visual_brief' => 'CargoRush hiring graphic with the position, qualifications, and application details.',
                'image_scene' => 'depot',
                'hiring' => $hiring,
            ],
        ]);
        $path = 'marketing/'.$company->id.'/hiring-'.Str::ulid().'.jpg';
        $disk = Storage::disk('local');
        $graphic = $images->render($company, $draft);
        abort_unless($disk->put($path, $graphic), 502, 'The hiring graphic could not be saved.');
        try {
            $draft->forceFill(['image_path' => $path])->saveOrFail();
        } catch (Throwable $error) {
            $disk->delete($path);
            throw $error;
        }

        return $this->payload($draft->toArray())->setStatusCode(201);
    }

    private function qualificationLines(array $qualifications): string
    {
        return $qualifications === [] ? '' : "Qualifications\n• ".implode("\n• ", $qualifications);
    }

    public function hiringPhoto(Request $request, Tenant $tenant, MarketingImages $images): Response
    {
        $input = $request->validate([
            'visual' => ['sometimes', 'required', 'string', Rule::in(array_keys(MarketingImages::HIRING_VISUALS))],
        ]);

        return response($images->hiringPhoto($tenant->company(), $input['visual'] ?? 'worker'), headers: [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function lastHiringListing(Position $position): JsonResponse
    {
        abort_unless($position->status === StatusValue::Active, 404);

        $draft = MarketingDraft::query()
            ->whereNull('marketing_plan_id')->whereNull('archived_at')->whereNotNull('content->hiring')
            ->where(fn ($query) => $query->where('content->hiring->position_id', $position->id)
                ->orWhere(fn ($legacy) => $legacy->whereNull('content->hiring->position_id')
                    ->whereNull('content->hiring->positions')->where('topic', $position->name)))
            ->latest()->latest('id')->first();
        if ($draft === null) {
            return $this->payload(['listing' => null]);
        }

        $hiring = $draft->content['hiring'];
        if (! array_key_exists('pay_basis', $hiring)) {
            $hiring += $this->previousHiringPay($hiring['compensation'] ?? '');
        }

        return $this->payload(['listing' => Arr::only($hiring, [
            'job_title', 'location', 'schedule', 'apply', 'urgent', 'visual', 'benefits',
            'pay_basis', 'pay_amount', 'allowance_offered', 'allowance_amount', 'allowance_basis',
        ])]);
    }

    private function previousHiringPay(string $compensation): array
    {
        // Earlier drafts saved the generated pay line without separate form fields.
        $fields = [];
        $bases = [
            'a trip' => 'per_trip', 'per-trip pay' => 'per_trip',
            'a day' => 'daily', 'daily rate' => 'daily',
            'a month' => 'monthly', 'monthly salary' => 'monthly',
        ];
        foreach (explode(' + ', mb_strtolower($compensation)) as $part) {
            if (! preg_match('/\A(?:₱(?<amount>[\d,.]+) )?(?<label>allowance|per-trip pay|daily rate|monthly salary|a trip|a day|a month)(?: (?<basis>a trip|a day|a month))?\z/u', $part, $matches)) {
                continue;
            }
            $amount = $matches['amount'] === '' ? null : (float) str_replace(',', '', $matches['amount']);
            if ($matches['label'] === 'allowance') {
                $fields['allowance_offered'] = true;
                $fields['allowance_amount'] = $amount;
                $fields['allowance_basis'] = $bases[$matches['basis'] ?? ''] ?? null;
            } else {
                $fields['pay_basis'] = $bases[$matches['label']];
                $fields['pay_amount'] = $amount;
            }
        }

        return $fields;
    }

    private function hiringCompensation(array $input): string
    {
        $pesos = static function (float $amount): string {
            return '₱'.number_format($amount, $amount === floor($amount) ? 0 : 2);
        };
        $details = [];
        if (isset($input['pay_basis'])) {
            $basis = PayBasis::from($input['pay_basis']);
            $details[] = isset($input['pay_amount'])
                ? $pesos((float) $input['pay_amount']).' '.$basis->unit()
                : match ($basis) {
                    PayBasis::PerTrip => 'Per-trip pay',
                    default => $basis->label(),
                };
        }
        if ($input['allowance_offered'] ?? false) {
            $allowance = isset($input['allowance_amount']) ? $pesos((float) $input['allowance_amount']).' allowance' : 'Allowance';
            $details[] = $allowance.(isset($input['allowance_basis']) ? ' '.PayBasis::from($input['allowance_basis'])->unit() : '');
        }

        return implode(' + ', $details);
    }
}
