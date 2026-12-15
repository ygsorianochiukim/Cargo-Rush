<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MarketingPlan extends Model
{
    use BelongsToCompany, HasUlids;

    public const DAYS = 5;

    protected $fillable = ['brief', 'daily_topics', 'afternoon_topics', 'include_afternoon', 'brand', 'discord_channel_id', 'status', 'discord_status', 'approved_ids', 'approved_at', 'failure_reason',
        'facebook_page_id', 'first_publish_at', 'second_publish_at'];

    protected $attributes = ['status' => 'queued', 'discord_status' => 'pending'];

    protected $visible = ['id', 'brief', 'daily_topics', 'afternoon_topics', 'include_afternoon', 'status', 'discord_status', 'approved_ids', 'approved_at', 'created_at', 'drafts', 'failure_reason', 'first_publish_at', 'second_publish_at'];

    protected $casts = ['brand' => 'array', 'daily_topics' => 'array', 'afternoon_topics' => 'array', 'include_afternoon' => 'boolean',
        'approved_ids' => 'array', 'approved_at' => 'datetime', 'first_publish_at' => 'immutable_datetime', 'second_publish_at' => 'immutable_datetime'];

    public function hasAfternoonPosts(): bool
    {
        return $this->include_afternoon || $this->second_publish_at !== null;
    }

    public function slotCount(): int
    {
        return self::DAYS * ($this->hasAfternoonPosts() ? 2 : 1);
    }

    public function dayForSlot(int $slot): int
    {
        return $this->hasAfternoonPosts() ? intdiv($slot - 1, 2) + 1 : $slot;
    }

    public function isAfternoonSlot(int $slot): bool
    {
        return $this->hasAfternoonPosts() && $slot % 2 === 0;
    }

    public function publishAtForSlot(int $slot): ?CarbonImmutable
    {
        $start = $this->isAfternoonSlot($slot) ? $this->second_publish_at : $this->first_publish_at;

        return $start?->addDays($this->dayForSlot($slot) - 1);
    }

    public function labelForSlot(int $slot): string
    {
        $day = 'Day '.$this->dayForSlot($slot);

        return $this->hasAfternoonPosts() ? $day.($this->isAfternoonSlot($slot) ? ' afternoon' : ' morning') : $day;
    }

    public function drafts(): HasMany
    {
        return $this->hasMany(MarketingDraft::class)->orderBy('plan_day');
    }
}
