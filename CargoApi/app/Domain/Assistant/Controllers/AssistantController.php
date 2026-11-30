<?php

declare(strict_types=1);

namespace App\Domain\Assistant\Controllers;

use App\Domain\Assistant\Models\AssistantDiscordUser;
use App\Domain\Assistant\Models\AssistantPairing;
use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Assistant\Requests\AssistantDiscordUserRequest;
use App\Domain\Assistant\Requests\AssistantSettingsRequest;
use App\Domain\Assistant\Services\AssistantPairingService;
use App\Domain\Assistant\Services\AssistantService;
use App\Domain\Assistant\Services\DiscordFinanceActivity;
use App\Domain\Assistant\Services\DiscordTestAlert;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\VirtualOperations\Models\OfficeAgent;
use App\Domain\VirtualOperations\Services\OfficeAgentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AssistantController extends ApiController
{
    public function __construct(
        private readonly AssistantService $assistant,
        private readonly AssistantPairingService $pairings,
    ) {}

    public function show(): JsonResponse
    {
        return $this->page();
    }

    public function update(AssistantSettingsRequest $request): JsonResponse
    {
        $input = $request->toInput();
        $developerFields = [...AssistantSetting::CHANNEL_FIELDS, 'discord_payment_alert_pesos'];
        abort_if(
            array_intersect_key($input, array_flip($developerFields)) !== []
                && ! $request->user()->hasPermission(Permission::DEVELOPER_ACCESS),
            403,
            'Developer Access is required to manage Discord channels and payment alerts.',
        );

        $this->assistant->update($input);

        return $this->page();
    }

    public function storeDiscordUser(AssistantDiscordUserRequest $request): JsonResponse
    {
        $this->assistant->addDiscordUser(
            $request->string('discord_id')->toString(),
            $request->input('label'),
            $request->has('may_confirm_receipts') ? $request->boolean('may_confirm_receipts') : null,
        );

        return $this->page();
    }

    public function destroyDiscordUser(AssistantDiscordUser $discordUser): JsonResponse
    {
        $this->assistant->removeDiscordUser($discordUser);

        return $this->page();
    }

    public function linkDiscordUser(Request $request, AssistantDiscordUser $discordUser): JsonResponse
    {
        abort_unless($request->user()->systemRole() === Role::Administrator
            && $request->user()->canAccessVirtualOperations(), 403);
        $input = $request->validate(['cargo_email' => ['present', 'nullable', 'email', 'max:255']]);
        $user = null;
        if ($input['cargo_email'] !== null) {
            $user = User::query()->where('email', $input['cargo_email'])->first();
            if ($user === null || $user->id === $this->assistant->settings()->bot_user_id
                || $user->roleRecord?->isActive() === false) {
                throw ValidationException::withMessages(['cargo_email' => 'Enter an active Cargo Rush account email in this company.']);
            }
            $held = $request->user()->permissions();
            abort_unless(in_array('*', $held, true) || array_diff($user->permissions(), $held) === [], 403);
        }

        $discordUser->cargoUser()->associate($user);
        $discordUser->save();

        return $this->page();
    }

    public function issueToken(): JsonResponse
    {
        $token = $this->assistant->issueToken();

        return $this->page(['token' => $token]);
    }

    public function revokeToken(): JsonResponse
    {
        $this->assistant->revokeToken();

        return $this->page();
    }

    public function approvePairing(AssistantPairing $pairing): JsonResponse
    {
        $this->pairings->approve($pairing);

        return $this->page();
    }

    public function dismissPairing(AssistantPairing $pairing): JsonResponse
    {
        $this->pairings->dismiss($pairing);

        return $this->page();
    }

    public function requestPairing(Request $request): JsonResponse
    {
        return $this->payload($this->pairings->request($request->ip()))->setStatusCode(201);
    }

    public function pollPairing(Request $request, AssistantPairing $pairing): JsonResponse
    {
        return $this->payload($this->pairings->poll($pairing, (string) $request->header('X-Pairing-Secret', '')));
    }

    public function botConfig(Request $request): JsonResponse
    {
        $this->mustBeTheBot($request);

        return $this->payload($this->assistant->botConfig());
    }

    public function botStatus(Request $request): JsonResponse
    {
        $this->mustBeTheBot($request);

        $status = $request->validate([
            'state' => ['required', 'in:online,connecting,no_token,refused'],
            'tag' => ['nullable', 'string', 'max:100'],
            'servers' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'guilds' => ['sometimes', 'array', 'list', 'max:100'],
            'guilds.*' => ['required', 'array:id,name'],
            'guilds.*.id' => ['required', 'string', 'distinct', 'regex:/^[1-9][0-9]{16,19}$/D'],
            'guilds.*.name' => ['required', 'string', 'max:100'],
            'invite_url' => ['nullable', 'url', 'max:300'],
            'error' => ['nullable', 'string', 'max:300'],
            'finance_error' => ['nullable', 'string', 'max:300'],
            'hr_error' => ['nullable', 'string', 'max:300'],
        ]);

        $this->assistant->reportStatus($status);

        return $this->noContent();
    }

    public function finishOfficeAgentChannel(Request $request, OfficeAgent $officeAgent): JsonResponse
    {
        $this->mustBeTheBot($request);
        if ($request->has('guild_id')) {
            $server = $request->validate([
                'guild_id' => ['required', 'string', 'regex:/^[1-9][0-9]{16,19}$/D'],
                'channel_id' => ['prohibited'],
                'error' => ['prohibited'],
            ]);
            abort_unless($officeAgent->selectDiscordServer($server['guild_id']), 409, 'This agent already has a Discord server.');

            return $this->noContent();
        }

        $input = $request->validate([
            'channel_id' => ['required_without:error', 'prohibits:error', 'string', 'regex:/^[1-9][0-9]{16,19}$/D'],
            'error' => ['required_without:channel_id', 'string', 'max:240'],
        ]);
        abort_if(isset($input['channel_id']) && $officeAgent->discord_guild_id === null, 409);

        OfficeAgent::query()->whereKey($officeAgent->id)->whereNull('discord_channel_id')->update([
            'discord_channel_id' => $input['channel_id'] ?? null,
            'discord_error' => $input['error'] ?? null,
        ]);

        return $this->noContent();
    }

    public function askOfficeAgent(Request $request, OfficeAgent $officeAgent, OfficeAgentService $agents): JsonResponse
    {
        $this->mustBeTheBot($request);
        $input = $request->validate([
            'channel_id' => ['required', 'string'],
            'discord_id' => ['required', 'string', 'regex:/^[1-9][0-9]{16,19}$/D'],
            'question' => ['required', 'string', 'max:500'],
            'history' => ['sometimes', 'array', 'list', 'max:6'],
            'history.*' => ['required', 'string', 'max:500'],
        ]);
        abort_unless($officeAgent->discord_channel_id === $input['channel_id'], 403);
        $actor = AssistantDiscordUser::query()->where('discord_id', $input['discord_id'])->first()?->cargoUser;
        abort_if($actor === null || $actor->roleRecord?->isActive() === false, 403,
            'Link this Discord account to an active Cargo Rush account in Assistant Settings.');

        return $this->payload($agents->answer($actor, $officeAgent->id, $input['question'], $input['history'] ?? []));
    }

    public function financeActivity(Request $request, DiscordFinanceActivity $activity): JsonResponse
    {
        $this->mustBeTheBot($request);
        $settings = $this->assistant->settings();
        abort_unless($settings->enabled && $settings->discord_finance_channel_id !== null
            && $request->user()->hasPermission('billing.view'), 403);

        $input = $request->validate([
            'day' => ['required', 'date_format:Y-m-d'],
            'timezone' => ['required', 'timezone'],
            'kind' => ['required', 'in:runs,changes,payments,receipt-expenses,aged-receivables,cutoff-reminders'],
            'alerts' => ['sometimes', 'boolean'],
            'after' => ['sometimes', 'string', 'regex:/^[A-Za-z0-9]{1,26}$/'],
        ]);

        return $this->payload($activity->page($settings, $input));
    }

    public function pendingTestAlert(Request $request, DiscordTestAlert $testAlert): JsonResponse
    {
        $this->mustBeTheBot($request);

        return $this->payload(['test' => $testAlert->pending()]);
    }

    public function finishTestAlert(Request $request, DiscordTestAlert $testAlert, string $test): JsonResponse
    {
        $this->mustBeTheBot($request);
        $input = $request->validate([
            'status' => ['required', 'in:delivered,failed'],
            'guild_id' => ['required_if:status,delivered', 'string', 'regex:/^[1-9][0-9]{16,19}$/'],
            'message_id' => ['required_if:status,delivered', 'string', 'regex:/^[1-9][0-9]{16,19}$/'],
        ]);
        $testAlert->finish($test, $input['status'], $input['guild_id'] ?? null, $input['message_id'] ?? null);

        return $this->noContent();
    }

    private function mustBeTheBot(Request $request): void
    {
        $token = $request->user()?->currentAccessToken();

        abort_unless(
            $token instanceof PersonalAccessToken && $this->assistant->isBotToken($token),
            403,
            'Only the Discord assistant token can read this.',
        );
    }

    /** @param array<string, mixed> $meta */
    private function page(array $meta = []): JsonResponse
    {
        $overview = $this->assistant->overview();
        if (! request()->user()->hasPermission(Permission::DEVELOPER_ACCESS)) {
            foreach ([...AssistantSetting::CHANNEL_FIELDS, 'discord_payment_alert_pesos'] as $field) {
                unset($overview[$field]);
            }
        }

        return $this->payload([...$overview, 'pairings' => $this->pairings->waiting()], $meta);
    }
}
