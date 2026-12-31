<?php

declare(strict_types=1);

namespace App\Domain\Automation\Requests;

use App\Domain\Assistant\Models\AssistantSetting;
use App\Domain\Assistant\Requests\AssistantSettingsRequest;

class AutomationBotSettingsRequest extends AssistantSettingsRequest
{
    public function rules(): array
    {
        return ['daily_funds_email' => ['sometimes', 'nullable', 'string', 'max:254', 'email:filter']] + array_intersect_key(parent::rules(), array_flip([
            'enabled', ...AssistantSetting::CHANNEL_FIELDS, 'discord_payment_alert_pesos', 'discord_billing_guild_id', 'discord_finance_actions',
        ]));
    }
}
