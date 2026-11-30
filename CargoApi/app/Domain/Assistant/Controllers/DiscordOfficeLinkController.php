<?php

declare(strict_types=1);

namespace App\Domain\Assistant\Controllers;

use App\Domain\Assistant\Models\AssistantDiscordUser;
use App\Domain\Assistant\Services\DiscordOfficeLink;
use App\Domain\Shared\Http\Controllers\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DiscordOfficeLinkController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        return $this->payload(AssistantDiscordUser::query()->where('cargo_user_id', $request->user()->id)
            ->orderBy('label')->get(['id', 'discord_id', 'label'])->all());
    }

    public function store(Request $request, DiscordOfficeLink $links): JsonResponse
    {
        $input = $request->validate([
            'code' => ['required', 'string', 'regex:/^[a-f0-9]{24}$/D'],
            'confirm' => ['required', 'boolean'],
        ]);

        return $this->payload($links->resolve($request->user(), $input['code'], $input['confirm']));
    }

    public function destroy(Request $request, string $discordUser): JsonResponse
    {
        $updated = AssistantDiscordUser::query()->whereKey($discordUser)
            ->where('cargo_user_id', $request->user()->id)->update(['cargo_user_id' => null]);
        abort_unless($updated, 404);

        return $this->noContent();
    }
}
