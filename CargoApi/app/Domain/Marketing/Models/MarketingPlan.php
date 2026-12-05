<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MarketingPlan extends Model
{
    use BelongsToCompany, HasUlids;

    public const DAYS = 5;

    protected $fillable = ['brief', 'daily_topics', 'brand', 'discord_channel_id', 'status', 'discord_status', 'approved_ids', 'approved_at', 'failure_reason',
        'facebook_page_id', 'first_publish_at'];

    protected $attributes = ['status' => 'queued', 'discord_status' => 'pending'];

    protected $visible = ['id', 'brief', 'daily_topics', 'status', 'discord_status', 'approved_ids', 'approved_at', 'created_at', 'drafts', 'failure_reason', 'first_publish_at'];

    protected $casts = ['brand' => 'array', 'daily_topics' => 'array', 'approved_ids' => 'array', 'approved_at' => 'datetime', 'first_publish_at' => 'immutable_datetime'];

    public function drafts(): HasMany
    {
        return $this->hasMany(MarketingDraft::class)->orderBy('plan_day');
    }
}
