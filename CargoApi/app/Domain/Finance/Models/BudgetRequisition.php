<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;

class BudgetRequisition extends Model
{
    use BelongsToCompany, HasUlids;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    public const SAVINGS = 'savings';

    public const CASH_ON_HAND = 'cash_on_hand';

    protected $fillable = ['requested_by', 'title', 'purpose', 'amount_cents', 'needed_on', 'transfer_destination', 'budget_subcategory'];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'requested_by' => 'integer',
            'needed_on' => 'date',
            'decided_at' => 'datetime',
            'disbursed_on' => 'date',
            'received_at' => 'datetime',
            'disbursed_at' => 'datetime',
            'disbursement_cancelled_at' => 'datetime',
        ];
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function resubmission(): HasOne
    {
        return $this->hasOne(self::class, 'reapplied_from_id');
    }

    public static function canManageFunds(User $user): bool
    {
        return $user->hasPermission('expenses.manage') || $user->hasPermission('finance.manage');
    }

    public function allowsDecisionBy(User $user, string $decision): bool
    {
        return $user->hasPermission(Permission::BUDGET_APPROVE)
            && ($this->requested_by !== $user->id
                || ($decision === self::APPROVED && $user->isOfficerInCharge()));
    }

    public function recordDecision(User $reviewer, string $status, ?string $note = null): self
    {
        abort_unless($this->allowsDecisionBy($reviewer, $status), 403, 'Another approver must decide your budget request.');

        return DB::transaction(function () use ($reviewer, $status, $note): self {
            $destination = $this->transfer_destination;
            $updated = self::query()->whereKey($this->id)->where('status', self::PENDING)->update([
                'status' => $status,
                'decision_note' => $note,
                'decided_by' => $reviewer->id,
                'decided_at' => now(),
                'funding_source' => $status === self::APPROVED ? self::SAVINGS : null,
            ]);
            abort_unless($updated === 1, 409, 'This budget request has already been decided.');

            // Keep the decision queued even if it precedes the first Discord delivery.
            if ($this->discord_message_id === null) {
                $channel = AssistantSetting::query()->where('enabled', true)->value('discord_budget_channel_id');
                if ($channel !== null) {
                    self::query()->whereKey($this->id)->whereNull('discord_message_id')->update(['discord_channel_id' => $channel]);
                }
            }

            if ($status === self::APPROVED) {
                $funds = app(CashFlowFunds::class);
                if ($destination !== null) {
                    $funds->transfer($reviewer, $this->id, $destination, $this->amount_cents, $this->budget_subcategory);
                } else {
                    $funds->post($this->company_id, 'budget_approval', $this->id, [
                        'savings_balance_cents' => -$this->amount_cents,
                        'cash_on_hand_cents' => $this->amount_cents,
                    ], $reviewer->id, subcategory: $this->budget_subcategory);
                }
            }

            return $this->refresh()->load(['requester:id,name', 'reviewer:id,name']);
        }, 3);
    }
}
