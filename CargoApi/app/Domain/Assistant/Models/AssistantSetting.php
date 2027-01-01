<?php

declare(strict_types=1);

namespace App\Domain\Assistant\Models;

use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AssistantSetting extends Model
{
    use BelongsToCompany, HasUlids;

    public const PROVIDERS = [
        'deepseek' => ['label' => 'DeepSeek', 'model' => 'deepseek-v4-pro'],
        'openai' => ['label' => 'OpenAI', 'model' => 'gpt-4.1'],
    ];

    public const BOT_ROLES = ['accountant', 'administrator'];

    public const CHANNEL_FIELDS = [
        'discord_assistant_channel_id', 'discord_finance_channel_id', 'discord_finance_alerts_channel_id',
        'discord_hr_channel_id', 'discord_billing_channel_id', 'discord_budget_channel_id',
        'discord_shareholders_channel_id',
    ];

    protected $fillable = [
        'enabled', 'llm_provider', 'llm_model', 'llm_api_key', 'llm_key_hint', 'llm_thinking',
        'discord_token', 'discord_token_hint', 'bot_role', 'bot_user_id',
        'daily_funds_email', ...self::CHANNEL_FIELDS, 'discord_payment_alert_pesos', 'discord_billing_guild_id', 'discord_finance_actions',
    ];

    protected $hidden = ['llm_api_key', 'discord_token', 'daily_funds_email'];

    protected $attributes = [
        'enabled' => false,
        'discord_finance_actions' => false,
        'llm_provider' => 'deepseek',
        'llm_thinking' => false,
        'bot_role' => 'accountant',
        'discord_billing_channel_id' => null,
        'discord_billing_guild_id' => null,
    ];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'discord_finance_actions' => 'boolean',
            'llm_thinking' => 'boolean',
            'llm_api_key' => 'encrypted',
            'discord_token' => 'encrypted',
            'discord_payment_alert_pesos' => 'integer',
        ];
    }

    public function allowsChannelCashAdvanceDecisions(): bool
    {
        return $this->enabled && $this->discord_budget_channel_id !== null
            && $this->discord_budget_channel_id === $this->discord_cash_advance_approval_channel_id;
    }

    public function botUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'bot_user_id');
    }

    /** @param 'llm_api_key'|'discord_token' $field */
    public function readableCredential(string $field): ?string
    {
        try {
            return $this->getAttribute($field);
        } catch (DecryptException) {
            return null;
        }
    }

    public function originalIsEquivalent($key)
    {
        try {
            return parent::originalIsEquivalent($key);
        } catch (DecryptException $exception) {
            if (! in_array($key, ['llm_api_key', 'discord_token'], true)) {
                throw $exception;
            }

            return false;
        }
    }

    public function modelName(): string
    {
        return $this->llm_model ?: self::PROVIDERS[$this->llm_provider]['model'] ?? self::PROVIDERS['deepseek']['model'];
    }
}
