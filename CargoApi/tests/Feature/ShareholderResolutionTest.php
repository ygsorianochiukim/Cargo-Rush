<?php

declare(strict_types=1);

use App\Domain\Assistant\Services\AssistantService;
use App\Domain\Dashboard\Models\ShareholderResolution;
use App\Domain\Dashboard\Services\ShareholderResolutions;
use App\Domain\Identity\Models\User;

it('numbers memo proposals by company and year and keeps pending memos private', function (): void {
    $this->travelTo(now('Asia/Manila')->setDate(2026, 12, 31)->setTime(23, 30));
    $editor = User::factory()->create(['role' => 'owner', 'portal_access' => ['shareholder_document_upload' => true]]);
    $viewer = User::factory()->create(['role' => 'owner']);
    $other = $this->makeCompany('Other shareholders');
    $otherEditor = $this->asCompany($other, fn () => User::factory()->create([
        'role' => 'owner', 'portal_access' => ['shareholder_document_upload' => true],
    ]));
    $path = '/api/v1/shareholders/resolutions';
    $memo = ['title' => 'Operations update', 'body' => 'Confidential memo body'];

    $this->actingAs($viewer)->postJson($path.'/memos', $memo)->assertForbidden();
    $this->actingAs($editor)->postJson($path.'/memos', $memo)->assertAccepted()
        ->assertJsonPath('data.number', 'SR-2026-0001')->assertJsonPath('data.status', 'pending');
    $this->postJson($path.'/memos', $memo)->assertAccepted()->assertJsonPath('data.number', 'SR-2026-0002');
    $this->getJson($path)->assertOk()->assertJsonCount(2, 'data.resolutions');
    $this->getJson($path.'?number=SR-2026-0001')->assertOk()->assertJsonCount(1, 'data.resolutions')
        ->assertJsonPath('data.resolutions.0.number', 'SR-2026-0001');
    $this->actingAs($viewer)->getJson($path)->assertOk()->assertJsonCount(0, 'data.resolutions');
    $this->getJson($path.'?number=SR-2026-0001')->assertOk()->assertJsonCount(0, 'data.resolutions');
    $this->actingAs($otherEditor)->postJson($path.'/memos', $memo)->assertAccepted()
        ->assertJsonPath('data.number', 'SR-2026-0001');

    $this->travel(45)->minutes();
    $this->actingAs($editor)->postJson($path.'/memos', $memo)->assertAccepted()
        ->assertJsonPath('data.number', 'SR-2027-0001');
});

it('queues approved notices only for the paired bot in the configured channel and records delivery', function (): void {
    $editor = User::factory()->create();
    $otherCompany = $this->makeCompany('Other shareholder company');
    $otherEditor = $this->asCompany($otherCompany, fn () => User::factory()->create());
    $resolutions = app(ShareholderResolutions::class);
    $pending = $resolutions->submit($editor, 'memo', 'Draft memo', ['body' => 'Draft content']);
    $published = $resolutions->submit($editor, 'memo', 'Private memo title', ['body' => 'Private memo content']);
    $published->forceFill(['status' => ShareholderResolution::APPROVED, 'decided_at' => now()])->save();
    $other = $this->asCompany($otherCompany, function () use ($otherEditor, $resolutions) {
        $row = $resolutions->submit($otherEditor, 'memo', 'Other company memo', ['body' => 'Other content']);
        $row->forceFill(['status' => ShareholderResolution::APPROVED, 'decided_at' => now()])->save();

        return $row;
    });
    $channel = '123456789012345678';
    $message = '123456789012345679';
    $path = '/api/v1/assistant/shareholder-resolutions';
    $assistant = app(AssistantService::class);
    $assistant->settings()->update(['enabled' => true, 'discord_shareholders_channel_id' => $channel]);
    $token = $assistant->issueToken();
    config(['app.shareholder_url' => 'https://shareholders.example.test/']);

    $this->withToken($token)->getJson($path.'?channel_id='.$message)->assertForbidden();
    $this->getJson($path.'?channel_id='.$channel)->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $published->id)->assertJsonPath('data.0.number', $published->number())
        ->assertJsonPath('data.0.change', 'New memo')->assertJsonMissingPath('data.0.title')
        ->assertJsonMissingPath('data.0.payload')
        ->assertJsonPath('meta.register_url', 'https://shareholders.example.test/shareholder/resolutions');
    $receipt = ['channel_id' => $channel, 'message_id' => $message];
    $this->postJson($path.'/'.$pending->id.'/delivered', $receipt)->assertNotFound();
    $this->postJson($path.'/'.$other->id.'/delivered', $receipt)->assertNotFound();
    $this->postJson($path.'/'.$published->id.'/delivered', $receipt)->assertNoContent();
    $this->postJson($path.'/'.$published->id.'/delivered', $receipt)->assertNoContent();
    $this->getJson($path.'?channel_id='.$channel)->assertOk()->assertJsonCount(0, 'data');
    expect($published->fresh()->discord_message_id)->toBe($message);

    auth()->forgetGuards();
    $this->withoutToken()->actingAs($editor)->getJson($path.'?channel_id='.$channel)->assertForbidden();
});

it('publishes memos and announcements and gives real edits their own resolution', function (): void {
    $editor = User::factory()->create(['role' => 'owner', 'portal_access' => ['shareholder_document_upload' => true]]);
    $otherEditor = User::factory()->create(['role' => 'owner', 'portal_access' => ['shareholder_document_upload' => true]]);
    $viewer = User::factory()->create(['role' => 'owner']);
    $path = '/api/v1/shareholders/resolutions';
    $memo = ['title' => 'Operating memo', 'body' => 'Original message'];

    $this->actingAs($viewer)->postJson($path.'/notices', [...$memo, 'type' => 'memo'])->assertForbidden();
    $draft = $this->actingAs($editor)->postJson($path.'/memos', $memo)->assertAccepted()->json('data');
    $this->actingAs($otherEditor)->postJson($path.'/notices/'.$draft['id'].'/publish')->assertNotFound();
    $this->actingAs($editor)->postJson($path.'/notices/'.$draft['id'].'/publish')->assertOk()
        ->assertJsonPath('data.status', 'published')->assertJsonPath('data.number', $draft['number']);
    $this->postJson($path.'/notices/'.$draft['id'].'/publish')->assertOk()->assertJsonPath('data.number', $draft['number']);
    $announcement = $this->postJson($path.'/notices', [...$memo, 'type' => 'announcement'])->assertCreated()
        ->assertJsonPath('data.kind', 'announcement')->json('data');
    $this->patchJson($path.'/notices/'.$announcement['id'], $memo)->assertOk()
        ->assertJsonPath('data.number', $announcement['number']);

    $edit = [...$memo, 'body' => 'Updated message'];
    $this->actingAs($otherEditor)->patchJson($path.'/notices/'.$announcement['id'], $edit)->assertForbidden();
    $updated = $this->actingAs($editor)->patchJson($path.'/notices/'.$announcement['id'], $edit)->assertOk()
        ->assertJsonPath('data.kind', 'announcement_updated')->json('data');
    expect($updated['number'])->not->toBe($announcement['number']);
    $this->patchJson($path.'/notices/'.$announcement['id'], $edit)->assertOk()->assertJsonPath('data.number', $updated['number']);
    $this->patchJson($path.'/notices/'.$announcement['id'], [...$edit, 'body' => 'Stale edit'])->assertConflict();
    $this->actingAs($viewer)->getJson($path.'?number='.$updated['number'])->assertOk()
        ->assertJsonPath('data.resolutions.0.memo', 'Updated message')->assertJsonPath('data.resolutions.0.can_edit', false);
    $this->getJson($path.'?number='.$announcement['number'])->assertOk()
        ->assertJsonPath('data.resolutions.0.memo', 'Original message')->assertJsonPath('data.resolutions.0.superseded', true);

    $channel = '123456789012345678';
    $assistant = app(AssistantService::class);
    $assistant->settings()->update(['enabled' => true, 'discord_shareholders_channel_id' => $channel]);
    $token = $assistant->issueToken();
    auth()->forgetGuards();
    $this->withToken($token)->getJson('/api/v1/assistant/shareholder-resolutions?channel_id='.$channel)
        ->assertOk()->assertJsonCount(3, 'data')
        ->assertJsonFragment(['number' => $draft['number'], 'change' => 'New memo'])
        ->assertJsonFragment(['number' => $announcement['number'], 'change' => 'New announcement'])
        ->assertJsonFragment(['number' => $updated['number'], 'change' => 'Announcement updated'])
        ->assertJsonMissing(['memo' => 'Updated message']);
});
