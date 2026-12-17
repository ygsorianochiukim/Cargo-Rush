<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Controllers;

use App\Domain\Assistant\Services\AssistantService;
use App\Domain\Dashboard\Models\ShareholderResolution;
use App\Domain\Shared\Http\Controllers\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

class ShareholderResolutionDiscordController extends ApiController
{
    private const DISCORD_ID = ['required', 'string', 'regex:/\A[1-9][0-9]{16,19}\z/'];

    public function __construct(private readonly AssistantService $assistant) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeChannel($request);

        $pending = ShareholderResolution::query()
            ->whereIn('status', ShareholderResolution::PUBLIC_STATUSES)
            ->whereNull('discord_message_id')
            ->orderBy('decided_at')->orderBy('id')->limit(20)->get();
        $portal = config('app.shareholder_url');

        return $this->payload($pending->map(fn (ShareholderResolution $row): array => [
            'id' => $row->id,
            'number' => $row->number(),
            'change' => ShareholderResolution::KINDS[$row->kind],
        ])->all(), [
            'register_url' => $portal ? rtrim($portal, '/').'/shareholder/resolutions' : null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function delivered(Request $request, string $id): JsonResponse
    {
        $this->authorizeChannel($request);
        $messageId = $request->validate(['message_id' => self::DISCORD_ID])['message_id'];
        $row = ShareholderResolution::query()->whereIn('status', ShareholderResolution::PUBLIC_STATUSES)->findOrFail($id);
        ShareholderResolution::query()->whereKey($row->id)->whereNull('discord_message_id')
            ->update(['discord_message_id' => $messageId]);

        return $this->noContent();
    }

    private function authorizeChannel(Request $request): void
    {
        $token = $request->user()->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken && $this->assistant->isBotToken($token), 403);
        $channel = $request->validate(['channel_id' => self::DISCORD_ID])['channel_id'];
        $settings = $this->assistant->settings();
        abort_unless($settings->enabled && $settings->discord_shareholders_channel_id === $channel, 403,
            'Use the configured Discord shareholders channel.');
    }
}
