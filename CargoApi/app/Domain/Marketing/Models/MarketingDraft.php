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
        'original_publish_at', 'posted_now_day', 'replaces_draft_id', 'archived_at',
        'website_leads_count', 'messenger_leads_count', 'campaign_link_clicks', 'facebook_views', 'facebook_clicks'];

    protected $appends = ['has_image'];

    protected $casts = ['content' => 'array', 'trend' => 'array', 'publish_at' => 'immutable_datetime', 'published_at' => 'immutable_datetime', 'original_publish_at' => 'immutable_datetime', 'archived_at' => 'immutable_datetime',
        'campaign_link_clicks' => 'integer', 'facebook_views' => 'integer', 'facebook_clicks' => 'integer'];

    public function plan(): BelongsTo
    {
        return $this->belongsTo(MarketingPlan::class, 'marketing_plan_id');
    }

    public function leads(): HasMany
    {
        return $this->hasMany(MarketingLead::class);
    }

    public static function publishedEngagement(): array
    {
        $counts = static::query()->where('review_status', 'published')
            ->selectRaw('COUNT(*) AS posts, SUM(campaign_link_clicks) AS link_clicks, SUM(facebook_views) AS views, SUM(facebook_clicks) AS clicks,
                COUNT(campaign_link_clicks) AS linked_posts, COUNT(facebook_views) AS view_posts, COUNT(facebook_clicks) AS click_posts')
            ->firstOrFail();

        return [
            'published_posts' => (int) $counts->posts,
            'campaign_link_clicks' => $counts->link_clicks === null ? null : (int) $counts->link_clicks,
            'facebook_views' => $counts->views === null ? null : (int) $counts->views,
            'facebook_clicks' => $counts->clicks === null ? null : (int) $counts->clicks,
            'linked_posts' => (int) $counts->linked_posts,
            'view_posts' => (int) $counts->view_posts,
            'click_posts' => (int) $counts->click_posts,
        ];
    }

    protected function hasImage(): Attribute
    {
        return Attribute::get(fn (): bool => $this->image_path !== null);
    }
}
