<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\Dashboard\Services\CashFlowFunds;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\User;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BudgetRequisition extends Model
{
    use BelongsToCompany, HasUlids;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const DECLINED = 'declined';

    public const BANK = 'linked_bank';

    public const SAVINGS = 'savings';

    public const CASH_ON_HAND = 'cash_on_hand';

    public const APPROVAL_FUNDING_SOURCES = [self::SAVINGS, self::CASH_ON_HAND];

    public const FUNDING_SOURCES = [self::BANK, ...self::APPROVAL_FUNDING_SOURCES, 'shareholder_funds', 'net_income'];

    private const OIC_ROLES = ['oic', 'officer-in-charge', 'officer-in-charge-oic'];

    protected $fillable = ['requested_by', 'title', 'purpose', 'amount_cents', 'needed_on', 'transfer_destination'];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'requested_by' => 'integer',
            'needed_on' => 'date',
            'decided_at' => 'datetime',
            'disbursed_on' => 'date',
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

    public function canHandleDisbursement(User $user): bool
    {
        return $this->transfer_destination === null && $this->requested_by === $user->id && self::canManageFunds($user);
    }

    public function allowsDecisionBy(User $user, string $decision): bool
    {
        return $user->hasPermission(Permission::BUDGET_APPROVE)
            && ($this->requested_by !== $user->id
                || ($decision === self::APPROVED && $this->isOfficerInCharge($user)));
    }

    public function recordDecision(User $reviewer, string $status, ?string $note = null): self
    {
        abort_unless($this->allowsDecisionBy($reviewer, $status), 403, 'Another approver must decide your budget request.');

        return DB::transaction(function () use ($reviewer, $status, $note): self {
            $destination = $this->transfer_destination;
            $source = $destination === null ? self::CASH_ON_HAND : self::SAVINGS;
            $updated = self::query()->whereKey($this->id)->where('status', self::PENDING)->update([
                'status' => $status,
                'decision_note' => $note,
                'decided_by' => $reviewer->id,
                'decided_at' => now(),
                'funding_source' => $status === self::APPROVED ? $source : null,
            ]);
            abort_unless($updated === 1, 409, 'This budget request has already been decided.');

            if ($status === self::APPROVED) {
                $funds = app(CashFlowFunds::class);
                if ($destination !== null) {
                    $funds->transfer($reviewer, $this->id, $destination, $this->amount_cents);
                } else {
                    $funds->post($this->company_id, 'budget_approval', $this->id, [
                        'savings_balance_cents' => -$this->amount_cents,
                        'cash_on_hand_cents' => $this->amount_cents,
                    ], $reviewer->id);
                }
            }

            return $this->refresh()->load(['requester:id,name', 'reviewer:id,name']);
        }, 3);
    }

    private function isOfficerInCharge(User $user): bool
    {
        if (in_array($user->role, self::OIC_ROLES, true)) {
            return true;
        }

        $employee = $user->employee;
        if ($employee === null || $employee->company_id !== $user->company_id || ! $employee->isActive()) {
            return false;
        }

        if ($employee->position_id === null) {
            return in_array(Str::slug($employee->position), self::OIC_ROLES, true);
        }

        $position = $employee->jobPosition;

        return $position?->status === StatusValue::Active && $position->company_id === $user->company_id
            && (in_array($position->key, self::OIC_ROLES, true)
                || in_array(Str::slug($position->name), self::OIC_ROLES, true));
    }
}
