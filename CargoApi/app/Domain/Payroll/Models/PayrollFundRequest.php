<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Models;

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Hr\Models\Employee;
use App\Domain\Identity\Models\Permission;
use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class PayrollFundRequest extends Model
{
    use BelongsToCompany, HasUlids;

    protected $fillable = ['employee_id', 'requested_by', 'kind', 'amount_cents', 'note', 'loan_term', 'rate_bp'];

    protected $hidden = ['decided_by_discord_id'];

    protected function casts(): array
    {
        return ['amount_cents' => 'integer', 'loan_term' => 'integer', 'rate_bp' => 'integer'];
    }

    public static function canReview(User $user): bool
    {
        return $user->isOfficerInCharge() && $user->hasPermission(Permission::BUDGET_APPROVE);
    }

    public static function pendingForReview(User $user): array
    {
        return self::canReview($user) ? self::query()->with(['employee:id,first_name,last_name', 'requester:id,name'])
            ->where('status', 'pending')->oldest('id')->get()->toArray() : [];
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function recordDecision(User $reviewer, string $status): self
    {
        abort_unless(self::canReview($reviewer), 403, 'An OIC must review this request.');

        return $this->saveDecision($reviewer, $status);
    }

    public function recordChannelDecision(string $discordId, string $status, ?User $reviewer): self
    {
        $settings = AssistantSetting::query()->where('company_id', $this->company_id)->first();
        abort_unless($this->kind === 'cash_advance' && $settings?->allowsChannelCashAdvanceDecisions()
            && $this->discord_channel_id === $settings->discord_budget_channel_id && $this->discord_message_id, 403);

        return $this->saveDecision($reviewer, $status, $discordId);
    }

    private function saveDecision(?User $reviewer, string $status, ?string $discordId = null): self
    {
        return DB::transaction(function () use ($reviewer, $status, $discordId): self {
            $updated = self::query()->whereKey($this->id)->where('status', 'pending')
                ->when($discordId !== null, fn ($query) => $query->where('discord_channel_id', $this->discord_channel_id)
                    ->where('discord_message_id', $this->discord_message_id))
                ->update([
                    'status' => $status, 'decided_by' => $reviewer?->id, 'decided_at' => now(), 'decided_by_discord_id' => $discordId,
                ]);
            abort_unless($updated === 1, 409, 'This request has already been reviewed.');
            $channel = AssistantSetting::query()->where('enabled', true)->value('discord_budget_channel_id');
            if ($channel !== null) {
                self::query()->whereKey($this->id)->whereNull('discord_message_id')->update(['discord_channel_id' => $channel]);
            }

            return $this->refresh();
        });
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }
}
