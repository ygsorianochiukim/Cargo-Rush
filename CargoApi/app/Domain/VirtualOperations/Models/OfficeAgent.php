<?php

declare(strict_types=1);

namespace App\Domain\VirtualOperations\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class OfficeAgent extends Model
{
    use BelongsToCompany, HasUlids;

    protected $table = 'virtual_office_agents';

    protected $fillable = ['name', 'purpose', 'prompt', 'discord_guild_id'];

    public function selectDiscordServer(string $guildId): bool
    {
        static::query()->whereKey($this->id)->whereNull('discord_guild_id')->update([
            'discord_guild_id' => $guildId,
            'discord_error' => null,
        ]);

        return $this->refresh()->discord_guild_id === $guildId;
    }

    public function officeData(): array
    {
        return $this->only('id', 'name', 'purpose', 'prompt', 'discord_guild_id', 'discord_channel_id', 'discord_error');
    }
}
