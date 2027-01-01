<?php

declare(strict_types=1);

namespace App\Domain\Finance\Controllers;

use App\Domain\Assistant\Services\AssistantService;
use App\Domain\Finance\Models\BudgetRequisition;
use App\Domain\Finance\Services\FinanceQueue;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\User;
use App\Domain\Payroll\Models\PayrollFundRequest;
use App\Domain\Shared\Http\Controllers\ApiController;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class BudgetDiscordController extends ApiController
{
    private const DISCORD_ID = ['required', 'string', 'regex:/\A[1-9][0-9]{16,19}\z/'];

    public function __construct(private readonly AssistantService $assistant) {}

    public function linkCode(Request $request): JsonResponse
    {
        $settings = $this->assistant->settings();
        abort_unless($settings->enabled && $settings->discord_budget_channel_id !== null, 409,
            'Set up the Budget approvals channel in Discord bot settings first.');

        $user = $request->user();
        abort_unless($user->hasPermission(Permission::BUDGET_APPROVE)
            || ($settings->discord_finance_actions && FinanceQueue::canSettle($user)), 403);
        $code = Str::random(32);
        Cache::put($this->linkKey($code, $user->company_id), [
            'user_id' => $user->id,
            'channel_id' => $settings->discord_budget_channel_id,
        ], now()->addMinutes(10));

        return $this->payload(['code' => $code])->header('Cache-Control', 'private, no-store');
    }

    public function link(Request $request): JsonResponse
    {
        $channel = $this->channel($request);
        $input = $request->validate([
            'discord_user_id' => self::DISCORD_ID,
            'code' => ['required', 'string', 'regex:/\A[A-Za-z0-9]{32}\z/'],
        ]);
        $key = $this->linkKey($input['code'], $request->user()->company_id);
        $linked = Cache::lock($key.':lock', 15)->get(function () use ($key, $input, $channel): bool {
            $link = Cache::get($key);
            abort_unless($link && $link['channel_id'] === $channel, 422, 'This code is invalid or expired. Get a new code in Treasury or Budget Approvals.');
            $approver = User::query()->find($link['user_id']);
            abort_unless($approver && ($approver->hasPermission(Permission::BUDGET_APPROVE)
                || ($this->assistant->settings()->discord_finance_actions && FinanceQueue::canSettle($approver))),
                403, 'This Cargo Rush account no longer has finance access.');
            try {
                $approver->forceFill(['discord_budget_user_id' => $input['discord_user_id']])->saveOrFail();
            } catch (UniqueConstraintViolationException) {
                abort(409, 'This Discord account is already linked to another Cargo Rush account.');
            }
            Cache::forget($key);

            return true;
        });
        abort_unless($linked, 409, 'This code is being used. Try again.');

        return $this->noContent();
    }

    public function index(Request $request): JsonResponse
    {
        $channel = $this->channel($request);
        $queued = fn (Builder $query) => $query
            ->where(fn ($rows) => $rows
                ->where(fn ($pending) => $pending->where('status', BudgetRequisition::PENDING)
                    ->where(fn ($delivery) => $delivery->whereNull('discord_channel_id')->orWhere('discord_channel_id', '!=', $channel)))
                ->orWhere(fn ($decided) => $decided->where('status', '!=', BudgetRequisition::PENDING)
                    ->where('discord_channel_id', $channel)->whereNull('discord_resolved_at')))
            ->with(['requester:id,name', 'reviewer:id,name'])->orderBy('id')->limit(20)->get();

        $requisitions = $queued(BudgetRequisition::query())->toBase()
            ->concat($queued(PayrollFundRequest::query()->with('employee:id,first_name,last_name')));
        $channelApproval = $this->assistant->settings()->allowsChannelCashAdvanceDecisions();

        return $this->payload($requisitions->map(fn ($requisition): array => [
            ...$this->summary($requisition),
            'channel_approval' => $channelApproval && $requisition instanceof PayrollFundRequest && $requisition->kind === 'cash_advance',
            'message_id' => $requisition->discord_channel_id === $channel ? $requisition->discord_message_id : null,
        ])->all())->header('Cache-Control', 'private, no-store');
    }

    public function delivered(Request $request, string $requisition): JsonResponse
    {
        $channel = $this->channel($request);
        $message = $request->validate(['message_id' => self::DISCORD_ID])['message_id'];
        $row = $this->findRequest($requisition);
        $updated = $row->newQuery()->whereKey($row->id)
            ->where(fn ($rows) => $rows->whereNull('discord_channel_id')
                ->orWhere('discord_channel_id', '!=', $channel)
                ->orWhereNull('discord_message_id')
                ->orWhere('discord_message_id', $message))
            ->update(['discord_channel_id' => $channel, 'discord_message_id' => $message]);
        if ($updated !== 1) {
            $row->refresh();
            abort_unless($row->discord_channel_id === $channel && $row->discord_message_id === $message,
                409, 'This request already has a card in the budget channel.');
        }

        return $this->noContent();
    }

    public function resolved(Request $request, string $requisition): JsonResponse
    {
        $row = $this->postedRequest($request, $requisition);
        abort_if($row->status === BudgetRequisition::PENDING, 409);
        // An approval acknowledgement may arrive after Treasury has released the funds.
        if ($row instanceof PayrollFundRequest) {
            abort_if($request->boolean('released') !== ($row->status === 'disbursed'), 409);
        }
        $row->newQuery()->whereKey($row->id)->where('status', $row->status)->update(['discord_resolved_at' => now()]);

        return $this->noContent();
    }

    public function decide(Request $request, string $requisition): JsonResponse
    {
        $row = $this->postedRequest($request, $requisition);
        $input = $request->validate([
            'discord_user_id' => self::DISCORD_ID,
            'status' => ['required', 'in:approved,declined'],
        ]);
        $reviewer = User::query()->where('discord_budget_user_id', $input['discord_user_id'])->first();
        if ($row instanceof PayrollFundRequest && $row->kind === 'cash_advance'
            && $this->assistant->settings()->allowsChannelCashAdvanceDecisions()) {
            return $this->payload($this->summary($row->recordChannelDecision($input['discord_user_id'], $input['status'], $reviewer)));
        }

        abort_unless($reviewer?->hasPermission(Permission::BUDGET_APPROVE) && ($reviewer->roleRecord?->isActive() ?? true), 403,
            'Link your Cargo Rush budget approver account before using these buttons.');

        return $this->payload($this->summary($row->recordDecision($reviewer, $input['status'])));
    }

    private function channel(Request $request): string
    {
        $token = $request->user()->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken && $this->assistant->isBotToken($token), 403);
        $channel = $request->validate(['channel_id' => self::DISCORD_ID])['channel_id'];
        $settings = $this->assistant->settings();
        abort_unless($settings->enabled && $settings->discord_budget_channel_id === $channel, 403,
            'Use the configured Discord budget approvals channel.');

        return $channel;
    }

    private function findRequest(string $id): BudgetRequisition|PayrollFundRequest
    {
        return BudgetRequisition::query()->find($id) ?? PayrollFundRequest::query()->findOrFail($id);
    }

    private function postedRequest(Request $request, string $id): BudgetRequisition|PayrollFundRequest
    {
        $channel = $this->channel($request);
        $message = $request->validate(['message_id' => self::DISCORD_ID])['message_id'];

        $row = $this->findRequest($id);
        abort_unless($row->discord_channel_id === $channel && $row->discord_message_id === $message, 404);

        return $row;
    }

    private function linkKey(string $code, string $company): string
    {
        return 'budget-discord-link:'.$company.':'.hash('sha256', $code);
    }

    private function summary(BudgetRequisition|PayrollFundRequest $row): array
    {
        if ($row instanceof PayrollFundRequest) {
            $employee = $row->employee;

            return [
                'id' => $row->id,
                'kind' => $row->kind,
                'status' => $row->status === 'disbursed' ? 'approved' : $row->status,
                'released' => $row->status === 'disbursed',
                'title' => $employee ? trim($employee->first_name.' '.$employee->last_name) : ($row->requester?->name ?? 'Employee'),
                'purpose' => $row->note ?: 'Payroll request for approval.',
                'amount_cents' => $row->amount_cents,
                'needed_on' => null,
                'requester_name' => $row->requester?->name,
                'reviewer_name' => $row->reviewer?->name ?? ($row->decided_by_discord_id ? 'Discord user '.$row->decided_by_discord_id : null),
            ];
        }

        return [
            'id' => $row->id,
            'status' => $row->status,
            'title' => $row->title,
            'purpose' => $row->purpose,
            'amount_cents' => $row->amount_cents,
            'transfer_destination' => $row->transfer_destination,
            'budget_subcategory' => $row->budget_subcategory,
            'needed_on' => $row->needed_on?->toDateString(),
            'requester_name' => $row->requester?->name,
            'reviewer_name' => $row->reviewer?->name,
        ];
    }
}
