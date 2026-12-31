<?php

declare(strict_types=1);

namespace App\Domain\Finance\Controllers;

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Assistant\Services\AssistantService;
use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Finance\Models\Expense;
use App\Domain\Finance\Services\BudgetCategories;
use App\Domain\Finance\Services\ExpenseService;
use App\Domain\Finance\Services\FinanceQueue;
use App\Domain\Finance\Services\OwnerPayablesService;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Http\Controllers\ApiController;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trucker\Models\Trucker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class FinanceDiscordController extends ApiController
{
    private const ID = ['required', 'string', 'regex:/\A[1-9][0-9]{16,19}\z/'];

    public function __construct(private readonly AssistantService $assistant, private readonly FinanceQueue $queue) {}

    private function settings(Request $request, bool $register = false): AssistantSetting
    {
        $token = $request->user()->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken && $this->assistant->isBotToken($token), 403);
        $settings = $this->assistant->settings();
        abort_unless($settings->enabled && $settings->discord_finance_actions, 403);
        $channel = $request->validate(['channel_id' => self::ID])['channel_id'];
        abort_unless($register || $settings->discord_budget_channel_id === $channel, 403);

        return $settings;
    }

    public function register(Request $request): JsonResponse
    {
        $settings = $this->settings($request, true);
        $anchor = $request->validate(['finance_channel_id' => self::ID])['finance_channel_id'];
        $channel = $request->input('channel_id');
        DB::transaction(function () use ($settings, $anchor, $channel): void {
            $row = AssistantSetting::query()->lockForUpdate()->findOrFail($settings->id);
            abort_unless($row->enabled && $row->discord_finance_actions && $row->discord_finance_channel_id === $anchor, 403);
            if ($row->discord_budget_channel_id === $channel) {
                return;
            }
            abort_if($row->discord_budget_channel_id || in_array($channel, $row->only(AssistantSetting::CHANNEL_FIELDS), true), 409);
            $row->update(['discord_budget_channel_id' => $channel]);
        });

        return $this->noContent();
    }

    public function index(Request $request): JsonResponse
    {
        $this->settings($request);

        return $this->payload([
            ...$this->queue->discordQueue(),
            'frontend' => config('app.frontend_url'),
        ])->header('Cache-Control', 'private, no-store');
    }

    private function reviewer(Request $request): User
    {
        $this->settings($request);
        $discord = $request->validate(['discord_user_id' => self::ID])['discord_user_id'];
        $user = User::query()->where('discord_budget_user_id', $discord)->first();
        abort_unless($user && FinanceQueue::canSettle($user), 403,
            'Link a Cargo Rush account with Finance access and permission to settle expenses or owner payments.');

        return $user;
    }

    private function reviewKey(User $user, Request $request, string $token): string
    {
        return implode(':', ['finance-review', $user->company_id, $user->id, $request->input('discord_user_id'),
            $request->input('channel_id'), $token]);
    }

    public function review(Request $request, Tenant $tenant): JsonResponse
    {
        $user = $this->reviewer($request);
        $request->validate([
            'index' => ['required_without:truck_key', 'missing_with:truck_key', 'integer', 'min:0'],
            'truck_key' => ['required_without:index', 'string', 'regex:/\A[a-f0-9]{32}\z/'],
            'version' => ['required_with:truck_key', 'string', 'regex:/\A[a-f0-9]{24}\z/'],
        ]);
        $items = $this->queue->eligible($user);
        if ($request->has('truck_key')) {
            $items = array_values(array_filter($items, static function (array $item) use ($request): bool {
                $card = collect(FinanceQueue::truckCards($item))->firstWhere('key', '===', $request->input('truck_key'));

                return $card && $card['version'] === $request->input('version');
            }));
            abort_unless(count($items) === 1, 409, 'This truck bill changed, was settled or is unavailable to you. Refresh the finance queue.');
        }
        if (! $items) {
            return $this->payload(['count' => 0]);
        }
        $index = min($request->integer('index'), count($items) - 1);
        $item = $items[$index];
        $token = Str::random(32);
        Cache::put($this->reviewKey($user, $request, $token), $item, now()->addMinutes(5));

        return $this->payload([
            'count' => count($items), 'index' => $index, 'token' => $token,
            'bill' => [
                ...Arr::only($item, ['id', 'name', 'detail', 'amount_cents', 'due_on', 'settle_at',
                    'period_start', 'period_end', 'recorded_on', 'credit_card_label']),
                'trucks' => array_map(static fn (array $row) => Arr::only($row, ['plate', 'net_cents']), $item['truck_breakdown'] ?? []),
            ],
            'categories' => BudgetCategories::for($tenant->company()),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function settle(Request $request, ExpenseService $expenses, OwnerPayablesService $owners): JsonResponse
    {
        $user = $this->reviewer($request);
        $input = $request->validate([
            'token' => ['required', 'string', 'regex:/\A[A-Za-z0-9]{32}\z/'],
            'amount_cents' => ['required', 'integer', 'min:1'],
            'reference' => ['nullable', 'string', 'max:120'],
            ...CashFlowFunds::paymentRules(),
        ]);
        $key = $this->reviewKey($user, $request, $input['token']);
        $item = Cache::get($key);
        abort_unless($item && $item['amount_cents'] === (int) $input['amount_cents'], 409,
            'Review the bill again. The amount must match and the review expires after five minutes.');
        $owner = $item['settle_at'] === OwnerPayablesService::SETTLE_AT;
        abort_unless($user->hasPermission($owner ? 'truckers.manage' : 'expenses.manage'), 403);
        DB::transaction(function () use ($owner, $item, $user, $input, $expenses, $owners): void {
            $record = $owner
                ? Trucker::query()->lockForUpdate()->findOrFail($item['trucker_id'])
                : Expense::query()->lockForUpdate()->findOrFail($item['id']);
            $current = collect($this->queue->eligible($user))->firstWhere('id', $item['id']);
            abort_unless($current === $item, 409, 'This bill changed or was settled. Review the current queue.');
            if (! $owner) {
                $expenses->settle($record, $input['funding_source'], $user->id, $input['budget_subcategory'], $item['credit_card_id'] ?? null);

                return;
            }

            abort_if(blank($input['reference'] ?? null), 422, 'Enter the bank transfer reference.');
            $payout = $owners->settle(
                owner: $record, start: Carbon::parse($item['period_start']), end: Carbon::parse($item['period_end']),
                reference: $input['reference'], recordedBy: $user->id, method: 'bank_transfer', cleared: false,
                fundingSource: $input['funding_source'], subcategory: $input['budget_subcategory'],
            );
            abort_unless(-$payout->amount_cents === $item['amount_cents'], 409, 'The payment changed. Review it again.');
        }, 3);
        Cache::forget($key);

        return $this->payload(['owner_transfer' => $owner, 'amount_cents' => $item['amount_cents']]);
    }
}
