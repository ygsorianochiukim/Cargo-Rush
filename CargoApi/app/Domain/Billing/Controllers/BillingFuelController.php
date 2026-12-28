<?php

declare(strict_types=1);

namespace App\Domain\Billing\Controllers;

use App\Domain\Assistant\Models\AssistantDiscordUser;
use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Assistant\Services\AssistantService;
use App\Domain\Billing\Models\BillingFuelReview;
use App\Domain\Billing\Services\BillingFuel;
use App\Domain\Billing\Services\FuelPriceImage;
use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Customer\Models\Customer;
use App\Domain\Shared\Http\Controllers\ApiController;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class BillingFuelController extends ApiController
{
    public function __construct(private readonly BillingFuel $fuel, private readonly AssistantService $assistant) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate(['cutoff' => ['sometimes', 'date_format:Y-m-d']]);
        $customerId = $this->customerId($request);
        $reviews = BillingFuelReview::query()->where('customer_id', $customerId)->withCount('changes')->latest('id');

        if (isset($input['cutoff'])) {
            $cutoff = $this->fuel->cutoff($input['cutoff'], $customerId);

            return $this->payload($reviews->where('cutoff_start', $cutoff['start'])->get()->all());
        }

        $page = $reviews->paginate($this->perPage($request));

        return $this->payload($page->items(), ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function changes(BillingFuelReview $review): JsonResponse
    {
        $page = $review->changes()->orderBy('id')->paginate($this->perPage(request()));

        return $this->payload($page->items(), ['page' => $page->currentPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]);
    }

    public function resolve(Request $request, BillingFuelReview $review): JsonResponse
    {
        $input = $request->validate(['action' => ['required', 'in:approve,dismiss'], ...$this->rowRules('sometimes')]);
        if (isset($input['rows'])) {
            $this->fuel->checkRows($input['rows'], $this->fuel->cutoff($review->cutoff_start, $review->customer_id), $review->customer_id);
        }

        return $this->payload($this->fuel->resolve($review, $input['action'], $request->user()->getAuthIdentifier(), $input['rows'] ?? null)->toArray());
    }

    public function reapply(Request $request): JsonResponse
    {
        $input = $request->validate(['cutoff' => ['required', 'date_format:Y-m-d']]);

        return $this->payload(['changes_count' => $this->fuel->reapply($input['cutoff'], $this->customerId($request))]);
    }

    public function uploadFromBilling(Request $request, FuelPriceImage $reader): JsonResponse
    {
        $input = $request->validate([
            'cutoff' => ['required', 'date_format:Y-m-d'],
            'image' => ['required_without:rows', 'prohibits:rows', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            ...$this->rowRules('sometimes'),
        ]);
        $customerId = $this->customerId($request, required: true);
        $cutoff = $this->fuel->cutoff($input['cutoff'], $customerId);
        $image = $input['image'] ?? null;
        $rows = $input['rows'] ?? Validator::make(
            ['rows' => $reader->read($image, $cutoff)],
            $this->rowRules('required'),
        )->validate()['rows'];
        $this->fuel->checkRows($rows, $cutoff, $customerId);

        $review = $this->fuel->submitFromBilling([
            'customer_id' => $customerId,
            'cutoff_start' => $cutoff['start'],
            'attachment_id' => 'web-'.Str::random(16),
            'discord_user_id' => '',
            'uploaded_by' => $request->user()->getAuthIdentifier(),
            'filename' => $image === null ? 'Manual fuel prices' : Str::limit($image->getClientOriginalName(), 255, ''),
            'rows' => $rows,
        ], applyImmediately: $image !== null);

        return $this->payload($review->toArray())->setStatusCode(201);
    }

    public function channel(Request $request): JsonResponse
    {
        $settings = $this->botSettings($request);
        $snowflake = ['required', 'string', 'regex:/^[1-9][0-9]{16,19}$/D'];
        $input = $request->validate(['channel_id' => $snowflake, 'guild_id' => $snowflake]);
        abort_unless($settings->discord_billing_guild_id === $input['guild_id'], 403);
        abort_if(in_array($input['channel_id'], $settings->only(array_diff(AssistantSetting::CHANNEL_FIELDS, ['discord_billing_channel_id'])), true), 422);
        abort_if($settings->discord_billing_channel_id !== null && $settings->discord_billing_channel_id !== $input['channel_id'], 409);
        $settings->newQuery()->whereKey($settings->id)->whereNull('discord_billing_channel_id')
            ->where('discord_billing_guild_id', $input['guild_id'])
            ->update(['discord_billing_channel_id' => $input['channel_id']]);

        $settings->refresh();
        abort_if($settings->discord_billing_channel_id === null, 409);

        return $this->payload(['channel_id' => $settings->discord_billing_channel_id]);
    }

    private function customerId(Request $request, bool $required = false): ?string
    {
        $id = $request->validate(['customer_id' => $required ? ['required', 'ulid'] : ['sometimes', 'required', 'ulid']])['customer_id'] ?? null;
        abort_if($id !== null && ! Customer::query()->whereKey($id)->exists(), 422, 'Choose a billing customer.');

        return $id;
    }

    public function reminder(Request $request): JsonResponse
    {
        $this->authorizeChannel($request);
        $today = CarbonImmutable::now(BillingCutoff::TIMEZONE)->startOfDay();
        $cutoff = $this->fuel->cutoff($today->toDateString());
        $day = CarbonImmutable::parse($cutoff['billing_to'], BillingCutoff::TIMEZONE)->subDays(3);
        $count = $today->equalTo($day) ? $this->fuel->invoices($cutoff)->count() : 0;

        return $this->payload(['reminder' => $today->equalTo($day) ? [...$cutoff, 'invoice_count' => $count] : null]);
    }

    public function context(Request $request): JsonResponse
    {
        $this->authorizeParticipant($request);
        $input = $request->validate(['cutoff' => ['sometimes', 'date_format:Y-m-d']]);
        $cutoff = $this->activeCutoff($input['cutoff'] ?? null);

        return $this->payload([
            ...$cutoff, 'reference_date' => CarbonImmutable::now(BillingCutoff::TIMEZONE)->toDateString(),
            'review_url' => $this->reviewUrl($cutoff['start']),
        ]);
    }

    public function overview(Request $request): JsonResponse
    {
        $this->authorizeParticipant($request);
        $input = $request->validate([
            'cutoff' => ['sometimes', 'date_format:Y-m-d'],
            'date' => ['sometimes', 'date_format:Y-m-d'],
            'latest' => ['sometimes', 'boolean'],
        ]);
        $date = $input['date'] ?? null;
        $periodDate = $date ?? $input['cutoff'] ?? null;
        if ($periodDate === null && $request->boolean('latest')) {
            $periodDate = BillingFuelReview::query()->whereNull('customer_id')->whereIn('status', ['pending', 'approved'])
                ->orderByDesc('cutoff_start')->value('cutoff_start');
        }
        $cutoff = $this->activeCutoff($periodDate);
        $reviews = BillingFuelReview::query()->whereNull('customer_id')->where('cutoff_start', $cutoff['start']);
        $approved = (clone $reviews)->where('status', 'approved')->latest('approved_at')->latest('id');
        $pending = (clone $reviews)->where('status', 'pending');
        $prices = static function (iterable $uploads) use ($date): array {
            $pricesByDate = [];
            foreach ($uploads as $upload) {
                foreach ($upload->rows as $row) {
                    if ($date === null || $row['date'] === $date) {
                        $pricesByDate[$row['date']] ??= [
                            'date' => $row['date'], 'cdo_cents' => (int) $row['cdo_cents'],
                            'butuan_cents' => (int) $row['butuan_cents'],
                        ];
                    }
                }
                if ($date !== null && isset($pricesByDate[$date])) {
                    break;
                }
            }
            krsort($pricesByDate);

            return array_values($pricesByDate);
        };

        return $this->payload([
            ...$cutoff,
            'reminder_on' => CarbonImmutable::parse($cutoff['billing_to'], BillingCutoff::TIMEZONE)->subDays(3)->toDateString(),
            'approved_prices' => $prices((clone $approved)->cursor()),
            'submitted_prices' => $prices((clone $pending)->latest('id')->cursor()),
            'pending_count' => $pending->count(),
            'approved_changes_count' => (int) ($approved->withCount('changes')->first()?->changes_count ?? 0),
            'review_url' => $this->reviewUrl($cutoff['start']),
        ]);
    }

    private function activeCutoff(?string $date): array
    {
        $today = CarbonImmutable::now(BillingCutoff::TIMEZONE);
        $cutoff = $this->fuel->cutoff($date ?? $today->toDateString());
        if ($date === null && $today->toDateString() < $cutoff['end']) {
            return $this->fuel->cutoff(CarbonImmutable::parse($cutoff['start'], BillingCutoff::TIMEZONE)->subDay()->toDateString());
        }

        return $cutoff;
    }

    public function upload(Request $request): JsonResponse
    {
        $this->authorizeParticipant($request);
        $input = $request->validate([
            'discord_user_id' => ['required', 'string', 'regex:/^[1-9][0-9]{16,19}$/D'],
            'attachment_id' => ['required', 'string', 'regex:/^[1-9][0-9]{16,19}$/D'],
            'filename' => ['required', 'string', 'max:255'],
            'cutoff' => ['required', 'date_format:Y-m-d'],
            ...$this->rowRules('required'),
        ]);
        $cutoff = $this->fuel->cutoff($input['cutoff']);
        $this->fuel->checkRows($input['rows'], $cutoff);
        $review = BillingFuelReview::query()->firstOrCreate(['attachment_id' => $input['attachment_id']], [
            'cutoff_start' => $cutoff['start'], 'filename' => $input['filename'],
            'rows' => $input['rows'], 'discord_user_id' => $input['discord_user_id'],
        ]);

        return $this->payload([
            'id' => $review->id, 'cutoff_start' => $review->cutoff_start, 'rows' => $review->rows,
            'status' => $review->status, 'review_url' => $this->reviewUrl($review->cutoff_start),
        ]);
    }

    private function botSettings(Request $request): AssistantSetting
    {
        $token = $request->user()?->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken && $this->assistant->isBotToken($token)
            && $request->user()->hasPermission('billing.view'), 403);
        $settings = $this->assistant->settings();
        abort_unless($settings->enabled, 403);

        return $settings;
    }

    private function authorizeChannel(Request $request): void
    {
        $settings = $this->botSettings($request);
        abort_unless($settings->discord_billing_channel_id !== null
            && $settings->discord_billing_channel_id === $request->input('channel_id'), 403);
    }

    private function authorizeParticipant(Request $request): void
    {
        $this->authorizeChannel($request);
        $input = $request->validate(['discord_user_id' => ['required', 'string', 'regex:/^[1-9][0-9]{16,19}$/D']]);
        abort_unless(AssistantDiscordUser::query()->where('discord_id', $input['discord_user_id'])->exists(), 403);
    }

    private function reviewUrl(string $start): ?string
    {
        $url = config('app.frontend_url');

        return $url ? rtrim($url, '/').'/billing?fuel='.$start : null;
    }

    private function rowRules(string $presence): array
    {
        return [
            'rows' => [$presence, 'array', 'list', 'min:1', 'max:12'],
            'rows.*' => ['array:date,cdo_cents,butuan_cents'],
            'rows.*.date' => ['required', 'date_format:Y-m-d', 'distinct'],
            'rows.*.cdo_cents' => ['required', 'integer', 'min:1', 'max:100000'],
            'rows.*.butuan_cents' => ['required', 'integer', 'min:1', 'max:100000'],
        ];
    }
}
