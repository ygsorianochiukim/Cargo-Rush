<?php

declare(strict_types=1);

namespace App\Domain\Hr\Controllers;

use App\Domain\Hr\Jobs\AssessJobInterview;
use App\Domain\Hr\Models\InterviewSetting;
use App\Domain\Hr\Models\JobInterview;
use App\Domain\Hr\Requests\InterviewApplicationRequest;
use App\Domain\Hr\Services\InterviewAi;
use App\Domain\Hr\Services\InterviewQuestions;
use App\Domain\Identity\Models\Position;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;

class PublicInterviewController extends ApiController
{
    public function __construct(private readonly Tenant $tenant, private readonly InterviewAi $ai) {}

    public function positions(): JsonResponse
    {
        return $this->inCompany(fn () => $this->payload(Position::query()->active()
            ->orderBy('position')->orderBy('name')->orderBy('id')->get(['id', 'name'])
            ->map(fn (Position $position) => ['id' => $position->id, 'title' => $position->name])->all()));
    }

    public function begin(InterviewApplicationRequest $request, string $id): JsonResponse
    {
        return $this->inCompany(function () use ($request, $id): JsonResponse {
            $existing = JobInterview::find($id);
            if ($existing) {
                return $this->candidate($existing);
            }
            $application = $request->safe()->except(['acknowledged']);
            $position = Position::query()->active()->find($application['role']);
            if (! $position) {
                throw ValidationException::withMessages(['role' => 'Choose a currently available position.']);
            }
            if (! in_array($application['licenseStatus'], ['Current', 'Expired'], true)) {
                unset($application['licenseClass'], $application['licenseExpiry']);
            }
            $application['positionTitle'] = $position->name;
            $settings = InterviewSetting::current();
            try {
                $interview = JobInterview::query()->firstOrCreate(['id' => $id], [
                    'application' => $application, 'answers' => [],
                    'questions' => InterviewQuestions::forPosition($position->name, (bool) $position->drives, $settings->canInterview()),
                ]);
            } catch (UniqueConstraintViolationException) {
                abort(404);
            }

            return $this->candidate($interview);
        });
    }

    public function show(string $id): JsonResponse
    {
        return $this->inCompany(fn () => $this->candidate(JobInterview::findOrFail($id)));
    }

    public function answer(Request $request, string $id): JsonResponse
    {
        $input = $request->validate([
            'index' => ['required', 'integer', 'min:0', 'max:4'],
            'answer' => ['required', 'string', 'max:2400'],
            'deferFollowUp' => ['sometimes', 'boolean'],
        ]);
        $endInterview = preg_match('/\Aend(?:\s+interview)?\z/i', trim($input['answer'])) === 1;

        return $this->inCompany(function () use ($id, $input, $endInterview): JsonResponse {
            return $this->withAnswerLock($id, function (JobInterview $interview) use ($id, $input, $endInterview): JsonResponse {
                $answers = $interview->answers;
                $index = (int) $input['index'];
                $answer = $input['answer'];
                if (($endInterview && $interview->submitted_at) || (isset($answers[$index]) && $answers[$index] === $answer)) {
                    return $this->candidate($interview);
                }
                $questions = $interview->questions;
                $adaptive = end($questions)['adaptive'] ?? false;
                $prepareNext = false;
                if ($endInterview) {
                    $interview->submitted_at = now();
                } else {
                    abort_if($interview->submitted_at || $index !== count($answers) || ! isset($questions[$index]) || ($questions[$index]['pending'] ?? false), 409, 'The current question is unavailable. Reload to continue.');
                    $answers[] = $answer;
                    $next = $index + 1;
                    $interview->answers = $answers;
                    if ($next === count($questions)) {
                        $interview->submitted_at = now();
                    } elseif ($adaptive) {
                        $questions[$next]['pending'] = true;
                        $interview->questions = $questions;
                        $prepareNext = ! ($input['deferFollowUp'] ?? false);
                    }
                }
                $interview->saveOrFail();
                if ($prepareNext) {
                    $this->prepareQuestion($interview, count($answers));
                }
                if ($interview->submitted_at && $adaptive && $answers !== []) {
                    try {
                        AssessJobInterview::dispatch($interview->company_id, $id);
                    } catch (Throwable $error) {
                        Log::warning('Automatic interview assessment unavailable.', ['error_type' => $error::class]);
                    }
                }

                return $this->candidate($interview);
            });
        });
    }

    public function nextQuestion(Request $request, string $id): JsonResponse
    {
        $input = $request->validate(['index' => ['required', 'integer', 'min:0', 'max:4']]);

        return $this->inCompany(fn () => $this->withAnswerLock($id, function (JobInterview $interview) use ($input): JsonResponse {
            $this->prepareQuestion($interview, (int) $input['index']);

            return $this->candidate($interview);
        }));
    }

    private function prepareQuestion(JobInterview $interview, int $index): void
    {
        $questions = $interview->questions;
        if ($interview->submitted_at || count($interview->answers) !== $index || ! ($questions[$index]['pending'] ?? false)) {
            return;
        }
        try {
            $settings = InterviewSetting::current();
            if ($settings->canInterview()) {
                $questions[$index]['prompt'] = $this->ai->followUp($settings, $interview, $questions[$index]);
            }
        } catch (Throwable $error) {
            Log::warning('Interview follow-up unavailable.', ['error_type' => $error::class]);
        }
        unset($questions[$index]['pending']);
        $interview->update(['questions' => $questions]);
    }

    private function withAnswerLock(string $id, Closure $callback): JsonResponse
    {
        $result = Cache::lock('job-interview:answer:'.$id, 30)->get(fn () => $callback(JobInterview::findOrFail($id)));
        abort_unless($result instanceof JsonResponse, 409, 'Your interview is being updated. Try again shortly.');

        return $result;
    }

    private function inCompany(Closure $callback): JsonResponse
    {
        $code = config('interview.company_code');
        $company = $code ? Company::query()->active()->where('code', $code)->first() : null;
        abort_unless($company, 503, 'The application portal is currently unavailable.');

        return $this->tenant->use($company, $callback);
    }

    private function candidate(JobInterview $interview): JsonResponse
    {
        $answered = count($interview->answers);
        $question = $interview->submitted_at ? null : ($interview->questions[$answered] ?? null);
        $preparing = $question['pending'] ?? false;

        return $this->payload([
            'role' => $interview->title(), 'reference' => $interview->reference(),
            'answered' => $answered, 'total' => count($interview->questions),
            'transcript' => $interview->transcript(),
            'question' => $question === null || $preparing ? null : ['competency' => $question['competency'], 'prompt' => $question['prompt']],
            'preparing' => $preparing,
            'completed' => (bool) $interview->submitted_at,
        ])->header('Cache-Control', 'private, no-store');
    }
}
