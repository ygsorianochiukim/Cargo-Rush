<?php

declare(strict_types=1);

namespace App\Domain\Hr\Controllers;

use App\Domain\Hr\Models\InterviewSetting;
use App\Domain\Hr\Models\JobInterview;
use App\Domain\Hr\Services\InterviewAi;
use App\Domain\Shared\Http\Controllers\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Throwable;

class InterviewReviewController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $page = JobInterview::query()->whereNotNull('submitted_at')->latest('submitted_at')->orderBy('id')
            ->paginate($this->perPage($request));

        return $this->payload([
            'aiAvailable' => InterviewSetting::current()->canReview(),
            'interviews' => $page->through($this->summary(...))->items(),
        ], ['page' => $page->currentPage(), 'last_page' => $page->lastPage()])->header('Cache-Control', 'private, no-store');
    }

    public function show(string $id): JsonResponse
    {
        return $this->details($this->submitted($id));
    }

    public function decide(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['Advance', 'Follow up', 'Decline'])], 'note' => ['nullable', 'string', 'max:2000']]);
        $interview = $this->submitted($id);
        $interview->update(['decision' => $data['decision'], 'reviewer_note' => $data['note'] ?? null]);

        return $this->details($interview->refresh());
    }

    public function assess(string $id, InterviewAi $ai): JsonResponse
    {
        $interview = $this->submitted($id);
        if (isset($interview->assessment['verdict'])) {
            return $this->details($interview);
        }
        $settings = InterviewSetting::current();
        abort_unless($settings->canReview(), 503, 'AI assessment is disabled.');
        $completed = Cache::lock('job-interview:assessment:'.$id, 45)->get(function () use ($interview, $settings, $ai): bool {
            $interview->refresh();
            if (! isset($interview->assessment['verdict'])) {
                try {
                    $interview->update(['assessment' => $ai->assess($settings, $interview)]);
                } catch (Throwable $error) {
                    Log::warning('Interview assessment unavailable.', ['error_type' => $error::class]);
                    abort(502, 'AI assessment is temporarily unavailable. You can retry or review the transcript.');
                }
            }

            return true;
        });
        abort_unless($completed, 409, 'An assessment is already in progress. Check again shortly.');

        return $this->details($interview->refresh());
    }

    public function settings(): JsonResponse
    {
        return $this->settingsResponse(InterviewSetting::current());
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'model' => ['required', 'string', 'max:120', 'regex:/\A[A-Za-z0-9][A-Za-z0-9_.:-]*\z/'],
            'apiToken' => ['nullable', 'string', 'max:512', 'regex:/\A[!-~]+\z/', 'prohibited_if:removeToken,true'],
            'removeToken' => ['required', 'boolean'],
            'interviewEnabled' => ['required', 'boolean'],
            'reviewEnabled' => ['required', 'boolean'],
        ]);
        $companyId = $request->user()->company_id;
        $settings = DB::transaction(function () use ($data, $companyId): InterviewSetting {
            DB::table('interview_settings')->insertOrIgnore(['company_id' => $companyId]);
            $settings = InterviewSetting::query()->lockForUpdate()->findOrFail($companyId);
            $settings->fill([
                'model' => $data['model'], 'interview_enabled' => $data['interviewEnabled'], 'review_enabled' => $data['reviewEnabled'],
            ]);
            if ($data['removeToken']) {
                $settings->api_token = null;
            } elseif (filled($data['apiToken'] ?? null)) {
                $settings->api_token = $data['apiToken'];
            }
            $settings->saveOrFail();

            return $settings;
        });

        return $this->settingsResponse($settings);
    }

    private function submitted(string $id): JobInterview
    {
        return JobInterview::query()->whereNotNull('submitted_at')->findOrFail($id);
    }

    private function summary(JobInterview $interview): array
    {
        return [
            'id' => $interview->id, 'reference' => $interview->reference(), 'name' => $interview->application['name'],
            'role' => $interview->title(), 'submittedAt' => $interview->submitted_at->toISOString(), 'decision' => $interview->decision,
        ];
    }

    private function details(JobInterview $interview): JsonResponse
    {
        $assessment = $interview->assessment;
        $label = $assessment['verdict'] ?? null;
        $result = match ($label) {
            'Evidence demonstrated' => 'Pass',
            'Follow-up needed', 'Insufficient evidence' => 'Fail',
            default => null,
        };

        return $this->payload([
            ...$this->summary($interview), 'application' => $interview->application, 'transcript' => $interview->transcript(),
            'assessment' => $assessment['notes'] ?? $assessment,
            'interviewVerdict' => $label === null ? null : ['result' => $result, 'label' => $label, 'rationale' => $assessment['rationale'] ?? ''],
            'reviewerNote' => $interview->reviewer_note ?? '',
        ])->header('Cache-Control', 'private, no-store');
    }

    private function settingsResponse(InterviewSetting $settings): JsonResponse
    {
        return $this->payload([
            'model' => $settings->model, 'apiTokenSet' => filled($settings->api_token),
            'interviewEnabled' => $settings->interview_enabled, 'reviewEnabled' => $settings->review_enabled,
        ])->header('Cache-Control', 'private, no-store');
    }
}
