<?php

declare(strict_types=1);

namespace App\Domain\Hr\Jobs;

use App\Domain\Hr\Models\InterviewSetting;
use App\Domain\Hr\Models\JobInterview;
use App\Domain\Hr\Services\InterviewAi;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

class AssessJobInterview implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public string $companyId, public string $interviewId) {}

    public function handle(Tenant $tenant, InterviewAi $ai): void
    {
        $tenant->use($this->companyId, function () use ($ai): void {
            Cache::lock('job-interview:assessment:'.$this->interviewId, 45)->get(function () use ($ai): void {
                $interview = JobInterview::query()->whereNotNull('submitted_at')->find($this->interviewId);
                $settings = InterviewSetting::current();
                if ($interview && ! isset($interview->assessment['verdict']) && $settings->canInterview()) {
                    $interview->update(['assessment' => $ai->assess($settings, $interview)]);
                }
            });
        });
    }
}
