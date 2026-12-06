<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Jobs;

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Marketing\Models\MarketingPlan;
use App\Domain\Marketing\Models\MarketingProfile;
use App\Domain\Marketing\Services\MarketingDiscord;
use App\Domain\Marketing\Services\MarketingGenerator;
use App\Domain\Marketing\Services\MarketingImages;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class BuildMarketingPlan implements ShouldQueue
{
    use Queueable;

    public const SEND = MarketingPlan::DAYS + 1;

    public int $tries = 1;

    public int $timeout = 80;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $companyId, public readonly string $planId, public readonly int $day = 0) {}

    public function handle(Tenant $tenant, MarketingGenerator $generator, MarketingImages $images, MarketingDiscord $discord): void
    {
        $tenant->use($this->companyId, function () use ($tenant, $generator, $images, $discord): void {
            $plan = MarketingPlan::query()->find($this->planId);
            $company = $tenant->company();
            if ($plan === null || $company === null) {
                return;
            }
            $settings = AssistantSetting::query()->first();

            if ($this->day === self::SEND) {
                if ($plan->status === 'ready' && MarketingPlan::query()->whereKey($plan->id)
                    ->where('discord_status', 'pending')->update(['discord_status' => 'sending', 'failure_reason' => null])) {
                    try {
                        if (blank($settings?->discord_token) || MarketingProfile::query()->value('discord_channel_id') !== $plan->discord_channel_id) {
                            throw new RuntimeException('Check the Marketing Discord setup.');
                        }
                        $plan->load('drafts');
                        foreach ($plan->drafts as $draft) {
                            if (in_array($draft->review_status, [null, 'pending'], true) && $draft->discord_review_message_id === null) {
                                $images->ensureCurrentBranding($company, $plan, $draft);
                            }
                        }
                        $discord->send($plan, $settings->discord_token);
                        $plan->update(['discord_status' => 'sent']);
                    } catch (Throwable $error) {
                        $plan->update(['discord_status' => 'failed', 'failure_reason' => $error instanceof HttpException
                            ? $error->getMessage()
                            : 'Discord delivery stopped. Check the bot connection and channel before retrying.']);
                        report($error);
                    }
                }

                return;
            }

            if ($this->day === 0) {
                if (! MarketingPlan::query()->whereKey($plan->id)->where('status', 'queued')->update(['status' => 'generating'])) {
                    return;
                }
                if (! $plan->drafts()->exists()) {
                    $drafts = $generator->generate($settings, $company->name, $plan->brand,
                        $plan->brief ?? 'Create a five-day Facebook plan for our logistics business.',
                        true, plan: true, dailyTopics: $plan->daily_topics ?? []);
                    DB::transaction(function () use ($plan, $drafts): void {
                        foreach ($drafts as $index => $draft) {
                            $plan->drafts()->create([
                                ...$draft,
                                'plan_day' => $index + 1,
                                'publish_at' => $plan->first_publish_at?->addDays($index),
                                'review_status' => $plan->first_publish_at === null ? null : 'pending',
                            ]);
                        }
                    });
                }
            } else {
                if ($plan->status !== 'generating') {
                    return;
                }
                $draft = $plan->drafts()->where('plan_day', $this->day)->firstOrFail();
                if ($draft->image_path === null) {
                    $images->generate($company, $plan, $draft);
                }
                if ($this->day === MarketingPlan::DAYS) {
                    $plan->update(['status' => 'ready']);
                }
            }

            self::dispatch($this->companyId, $this->planId, $this->day + 1);
        });
    }

    public function failed(?Throwable $error): void
    {
        app(Tenant::class)->use($this->companyId, function () use ($error): void {
            $plan = MarketingPlan::query()->whereKey($this->planId);
            if ($this->day === self::SEND) {
                $plan->whereIn('discord_status', ['pending', 'sending'])->update(['discord_status' => 'failed']);
            } else {
                $reason = $error instanceof HttpException && $error->getStatusCode() === 502
                    ? $error->getMessage()
                    : 'Generation stopped. Check the queue worker before retrying.';
                $plan->whereIn('status', ['queued', 'generating'])->update(['status' => 'failed', 'failure_reason' => $reason]);
            }
        });
    }
}
