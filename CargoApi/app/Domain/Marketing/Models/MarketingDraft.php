<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MarketingDraft extends Model
{
    use BelongsToCompany, HasUlids;

    public const FORMATS = ['photo', 'carousel', 'reel', 'text'];

    protected $fillable = ['topic', 'content', 'trend', 'plan_day', 'review_status', 'publish_at'];

    protected $visible = ['id', 'topic', 'content', 'trend', 'updated_at', 'has_image', 'plan_day', 'review_status', 'review_revision', 'publish_at', 'facebook_post_id',
        'original_publish_at', 'posted_now_day', 'replaces_draft_id',
        'website_leads_count', 'messenger_leads_count'];

    protected $appends = ['has_image'];

    protected $casts = ['content' => 'array', 'trend' => 'array', 'publish_at' => 'immutable_datetime', 'original_publish_at' => 'immutable_datetime'];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MarketingPlan::class, 'marketing_plan_id');
    }

    public function leads(): HasMany
    {
        return $this->hasMany(MarketingLead::class);
    }

    protected function hasImage(): Attribute
    {
        return Attribute::get(fn (): bool => $this->image_path !== null);
    }
}
