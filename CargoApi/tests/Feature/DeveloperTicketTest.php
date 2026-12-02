<?php

declare(strict_types=1);

use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\Role;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('local');
    $this->reporter = User::factory()->create(['role' => Role::Dispatcher->value]);
    $this->developer = User::factory()->create(['role' => Role::Administrator->value]);
    $this->developer->forceFill(['developer_access' => true])->save();
    $this->other = User::factory()->create(['role' => Role::Dispatcher->value]);
    $this->tickets = '/api/v1/developer-tickets';
    $this->runner = '/api/v1/developer-ticket-runner';
    $this->runnerToken = str_repeat('t', 64);
    config([
        'developer-tickets.runner_token' => $this->runnerToken,
        'developer-tickets.company' => $this->company->code,
        'developer-tickets.repository' => 'cargo-rush/office',
    ]);
    $this->report = [
        'title' => 'Trip list is empty',
        'description' => 'Open the trip list and select this cutoff.',
        'page' => '/trips',
    ];
});

it('limits ticket visibility and private screenshots to the reporter and company developers', function (): void {
    $id = $this->actingAs($this->reporter)->post($this->tickets, [
        ...$this->report, 'screenshot' => UploadedFile::fake()->image('page.png', 80, 60),
    ], ['Accept' => 'application/json'])->assertCreated()
        ->assertJsonPath('data.status', 'queued')->assertJsonPath('data.has_screenshot', true)->json('data.id');

    $attachment = "{$this->tickets}/{$id}/screenshot";
    $this->getJson($this->tickets)->assertOk()->assertJsonPath('data.0.id', $id);
    $this->get($attachment)->assertOk()->assertHeader('Content-Type', 'image/png');
    $this->actingAs($this->other)->getJson($this->tickets)->assertOk()->assertJsonCount(0, 'data');
    $this->get($attachment)->assertNotFound();
    $this->getJson($this->tickets.'/all')->assertForbidden();
    $this->patchJson($this->tickets.'/'.$id, ['action' => 'resolve'])->assertForbidden();

    $this->actingAs($this->developer)->getJson($this->tickets.'/all')->assertOk()->assertJsonPath('data.0.id', $id);
    $this->get($attachment)->assertOk();

    $outside = $this->asCompany($this->makeCompany('Another ticket tenant'), function (): User {
        $operator = User::factory()->create(['role' => Role::Administrator->value]);
        $operator->forceFill(['developer_access' => true])->save();

        return $operator;
    });
    $this->actingAs($outside)->getJson($this->tickets.'/all')->assertOk()->assertJsonCount(0, 'data');
    $this->get($attachment)->assertNotFound();
    $this->patchJson($this->tickets.'/'.$id, ['action' => 'resolve'])->assertNotFound();
});

it('hands a ticket to the runner once and records github review and developer resolution separately', function (): void {
    $id = $this->actingAs($this->reporter)->postJson($this->tickets, $this->report)->assertCreated()
        ->assertJsonPath('data.has_screenshot', false)->json('data.id');
    $this->postJson($this->runner.'/claim')->assertUnauthorized();
    $headers = ['Authorization' => 'Bearer '.$this->runnerToken];
    $claim = $this->postJson($this->runner.'/claim', [], $headers)->assertOk()
        ->assertJsonPath('data.id', $id)->assertJsonPath('data.repository', 'cargo-rush/office')->json('data.attempt');
    $this->postJson($this->runner.'/claim', [], $headers)->assertNoContent();
    $this->getJson($this->tickets)->assertOk()->assertJsonPath('data.0.status', 'working');

    $result = ['pr_number' => 42, 'summary' => 'Fixed cutoff filtering and verified two cases.'];
    $this->postJson($this->runner.'/'.$id.'/complete', $result, $headers)->assertNotFound();
    $this->postJson($this->runner.'/'.$id.'/complete', $result, [...$headers, 'X-Ticket-Attempt' => $claim])->assertNoContent();
    $this->postJson($this->runner.'/'.$id.'/complete', $result, [...$headers, 'X-Ticket-Attempt' => $claim])->assertConflict();
    $this->getJson($this->runner.'/pull-requests', $headers)->assertOk()->assertJsonPath('data.0.pr_number', 42);
    $this->getJson($this->tickets)->assertOk()->assertJsonPath('data.0.pr_status', 'draft')
        ->assertJsonPath('data.0.pr_url', 'https://github.com/cargo-rush/office/pull/42');

    $this->actingAs($this->developer)->patchJson($this->tickets.'/'.$id, ['action' => 'resolve'])->assertConflict();
    $this->patchJson($this->runner.'/'.$id.'/sync', ['pr_number' => 42, 'pr_status' => 'approved'], $headers)->assertNoContent();
    $this->patchJson($this->runner.'/'.$id.'/sync', ['pr_number' => 42, 'pr_status' => 'merged'], $headers)->assertNoContent();
    $this->actingAs($this->reporter)->getJson($this->tickets)->assertOk()->assertJsonPath('data.0.status', 'merged');
    $this->actingAs($this->developer)->patchJson($this->tickets.'/'.$id, ['action' => 'resolve'])
        ->assertOk()->assertJsonPath('data.status', 'resolved');
});
