<?php

declare(strict_types=1);

use App\Domain\Hr\Jobs\AssessJobInterview;
use App\Domain\Hr\Models\JobInterview;
use App\Domain\Hr\Services\InterviewAi;
use App\Domain\Hr\Services\InterviewQuestions;
use App\Domain\Identity\Models\Position;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Support\Tenant;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

it('runs public interviews and keeps the verdict, settings and decision behind tenant permissions', function (): void {
    config(['interview.company_code' => $this->company->code]);
    $companyId = $this->company->id;
    $role = Position::create(['key' => 'interview-driver', 'name' => 'Truck Driver', 'drives' => true]);
    $other = $this->makeCompany('Another interview company');
    $foreignRole = $this->asCompany($other, fn () => Position::create(['key' => 'forklift', 'name' => 'Forklift operator']));
    $admin = User::factory()->create(['role' => 'administrator', 'company_id' => $companyId]);
    $outsider = User::factory()->create(['role' => 'administrator', 'company_id' => $other->id]);
    $staff = User::factory()->create(['role' => 'driver', 'company_id' => $companyId]);
    Queue::fake();
    Http::preventStrayRequests();
    Http::fake(['https://api.openai.com/v1/responses' => function (Request $request) {
        expect($request->hasHeader('Authorization', 'Bearer fake-interview-token'))->toBeTrue()
            ->and($request['model'])->toBe('test-model')->and($request['store'])->toBeFalse();
        $input = json_decode($request['input'], true, flags: JSON_THROW_ON_ERROR);
        expect($input['role'])->toBe('Truck Driver');
        if ($request['text']['format']['name'] === 'interview_follow_up') {
            $turn = count($input['transcript']);
            expect(array_keys($input))->toBe(['role', 'transcript', 'nextCompetency', 'suggestedQuestion'])
                ->and($input['transcript'][$turn - 1]['answer'])->toBe("I reported the defect to supervisor {$turn}.");
            if ($turn === 2) {
                return Http::failedConnection();
            }
            $result = ['prompt' => "After speaking to supervisor {$turn}, what did you do next?"];
        } else {
            expect(array_keys($input))->toBe(['role', 'transcript'])->and($input['transcript'])->toHaveCount(5);
            $result = ['verdict' => 'Evidence demonstrated', 'rationale' => 'The applicant described reporting the defect.',
                'notes' => array_map(fn (array $entry) => ['observation' => 'Described an action.', 'evidence' => $entry['answer'], 'followUp' => ''], $input['transcript'])];
        }

        return Http::response(['output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode($result)]]]]]);
    }]);

    $base = '/api/v1/interview';
    $this->getJson($base.'/review')->assertUnauthorized();
    $this->actingAs($staff)->getJson($base.'/configuration')->assertForbidden();
    $this->actingAs($admin)->putJson($base.'/configuration', [
        'model' => 'test-model', 'apiToken' => 'fake-interview-token', 'removeToken' => false, 'interviewEnabled' => true, 'reviewEnabled' => true,
    ])->assertOk()->assertJsonPath('data.apiTokenSet', true)->assertDontSee('fake-interview-token');
    expect(DB::table('interview_settings')->value('api_token'))->not->toBe('fake-interview-token');

    auth()->forgetGuards();
    $this->getJson($base.'/positions')->assertOk()->assertJsonFragment(['id' => $role->id])->assertJsonMissing(['id' => $foreignRole->id]);
    $id = (string) Str::uuid();
    $candidate = $base.'/sessions/'.$id;
    $application = ['name' => 'Test candidate', 'email' => 'candidate@example.test', 'role' => $role->id,
        'education' => 'Secondary school', 'years' => '1–3 years', 'licenseStatus' => 'Current', 'acknowledged' => true];
    $this->withHeader('Origin', 'http://localhost:4175')->putJson($candidate, $application)
        ->assertOk()->assertJsonPath('data.total', 5)->assertJsonPath('data.transcript', [])->assertJsonMissingPath('data.application');
    $interview = JobInterview::findOrFail($id);
    $questions = $interview->questions;
    expect($questions[1]['adaptive'])->toBeTrue();
    unset($questions[1]['adaptive']); // Older interviews only marked the last question as adaptive.
    $interview->update(['questions' => $questions]);
    for ($index = 0; $index < 4; $index++) {
        $turn = $index + 1;
        $answer = "I reported the defect to supervisor {$turn}.";
        $payload = ['index' => $index, 'answer' => $answer, 'deferFollowUp' => true];
        $this->postJson($candidate.'/answers', $payload)
            ->assertOk()->assertJsonPath("data.transcript.{$index}.answer", $answer)
            ->assertJsonPath('data.preparing', true)->assertJsonPath('data.question', null);
        Http::assertSentCount($index);
        $this->getJson($candidate)->assertOk()->assertJsonPath('data.preparing', true);
        $this->postJson($candidate.'/answers', $payload)->assertOk()->assertJsonCount($turn, 'data.transcript');
        $this->postJson($candidate.'/next-question', ['index' => $turn])
            ->assertOk()->assertJsonPath('data.preparing', false)
            ->assertJsonPath('data.question.prompt', $turn === 2 ? $questions[$turn]['prompt'] : "After speaking to supervisor {$turn}, what did you do next?");
    }
    $this->getJson($candidate)->assertOk()->assertJsonCount(4, 'data.transcript')
        ->assertJsonPath('data.question.prompt', 'After speaking to supervisor 4, what did you do next?');
    $finalAnswer = ['index' => 4, 'answer' => 'A mechanic signed off on the repair.'];
    $this->postJson($candidate.'/answers', $finalAnswer)->assertOk()->assertJsonPath('data.completed', true)
        ->assertJsonCount(5, 'data.transcript')->assertJsonMissingPath('data.interviewVerdict');
    $this->postJson($candidate.'/answers', $finalAnswer)->assertOk();
    Queue::assertPushed(AssessJobInterview::class, 1);
    (new AssessJobInterview($companyId, $id))->handle(app(Tenant::class), app(InterviewAi::class));
    Http::assertSentCount(5);
    $this->getJson($candidate)->assertOk()->assertJsonMissingPath('data.assessment')->assertJsonMissingPath('data.decision');

    $this->actingAs($outsider)->getJson($base.'/review/'.$id)->assertNotFound();
    $this->actingAs($admin)->getJson($base.'/review/'.$id)->assertOk()
        ->assertJsonPath('data.interviewVerdict.label', 'Evidence demonstrated')->assertJsonPath('data.decision', null)
        ->assertJsonPath('data.interviewVerdict.result', 'Pass')
        ->assertJsonPath('data.assessment.4.evidence', $finalAnswer['answer']);
    $this->postJson($base.'/review/'.$id.'/decision', ['decision' => 'Follow up'])->assertOk()
        ->assertJsonPath('data.decision', 'Follow up')->assertJsonPath('data.interviewVerdict.label', 'Evidence demonstrated');
});

it('shows an initial fail with its reason while leaving the hiring decision open', function (string $label): void {
    $admin = User::factory()->create(['role' => 'administrator', 'company_id' => $this->company->id]);
    $interview = JobInterview::create([
        'id' => (string) Str::uuid(),
        'application' => ['name' => 'Applicant', 'role' => 'Helper'],
        'questions' => InterviewQuestions::forPosition('Helper', false, false),
        'answers' => ['I have loading experience.'],
        'submitted_at' => now(),
    ]);
    $review = '/api/v1/interview/review/'.$interview->id;

    $this->actingAs($admin)->getJson($review)->assertOk()->assertJsonPath('data.interviewVerdict', null);

    $interview->update(['assessment' => ['verdict' => $label, 'rationale' => 'The answer did not describe how the load was checked.', 'notes' => []]]);
    $this->getJson($review)->assertOk()
        ->assertJsonPath('data.interviewVerdict.result', 'Fail')
        ->assertJsonPath('data.interviewVerdict.label', $label)
        ->assertJsonPath('data.interviewVerdict.rationale', 'The answer did not describe how the load was checked.')
        ->assertJsonPath('data.decision', null);
})->with(['Follow-up needed', 'Insufficient evidence']);

it('submits an interview early without counting the command as an answer', function (string $command, array $answers): void {
    config(['interview.company_code' => $this->company->code]);
    Queue::fake();
    Http::fake();
    $interview = JobInterview::create([
        'id' => (string) Str::uuid(),
        'application' => ['name' => 'Applicant', 'role' => 'Helper'],
        'questions' => InterviewQuestions::forPosition('Helper', false, true),
        'answers' => $answers,
    ]);
    $session = '/api/v1/interview/sessions/'.$interview->id;
    $payload = ['index' => count($answers), 'answer' => $command];

    $this->postJson($session.'/answers', $payload)->assertOk()
        ->assertJsonPath('data.completed', true)->assertJsonPath('data.question', null)
        ->assertJsonPath('data.answered', count($answers))->assertJsonCount(count($answers), 'data.transcript');
    $this->postJson($session.'/answers', $payload)->assertOk();
    $this->getJson($session)->assertOk()->assertJsonPath('data.completed', true);

    expect($interview->refresh()->answers)->toBe($answers);
    Http::assertNothingSent();
    Queue::assertPushed(AssessJobInterview::class, $answers === [] ? 0 : 1);
})->with([
    ['end', []],
    ['  END   INTERVIEW  ', ['I checked the labels.']],
]);

it('uses handling scenarios for helpers flagged as drivers', function (): void {
    $questions = InterviewQuestions::forPosition('Helper', true, false);

    expect(array_column($questions, 'competency'))->toEqualCanonicalizing([
        'Relevant experience', 'Handling and safety', 'Team communication', 'Reliability and handover',
    ]);
});

it('imports legacy transcripts and verdicts without overwriting an existing review', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'cargo-interview-');
    try {
        $sqlite = new PDO('sqlite:'.$path);
        $sqlite->exec('CREATE TABLE interviews (id TEXT, application TEXT, questions TEXT, answers TEXT, assessment TEXT, decision TEXT, reviewer_note TEXT, created_at TEXT, submitted_at TEXT)');
        $id = (string) Str::uuid();
        $sqlite->prepare('INSERT INTO interviews VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([
            $id, '{"name":"Legacy applicant","role":"driver"}', '[{"competency":"Safety","prompt":"What did you do?"}]',
            '["I stopped the truck."]', '[{"evidence":"I stopped the truck."}]', 'Follow up', 'Call back', now()->toISOString(), now()->toISOString(),
        ]);
        $sqlite = null;
        $this->artisan('cargo:interviews-import', ['sqlite' => $path, 'company' => $this->company->code])->assertSuccessful();
        $interview = JobInterview::findOrFail($id);
        expect($interview->title())->toBe('Driver')->and($interview->reviewer_note)->toBe('Call back');
        $interview->update(['decision' => 'Advance']);
        $this->artisan('cargo:interviews-import', ['sqlite' => $path, 'company' => $this->company->code])->assertSuccessful();
        expect($interview->refresh()->decision)->toBe('Advance');
    } finally {
        unlink($path);
    }
});
