<?php

declare(strict_types=1);

use App\Domain\Marketing\Services\MarketingBrand;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $companyIds = DB::table('companies')->pluck('name', 'id')->filter(MarketingBrand::appliesTo(...))->keys();
        $drafts = DB::table('marketing_drafts')
            ->whereIn('company_id', $companyIds)
            ->whereNull('facebook_post_id')
            ->whereNull('published_at')
            ->where(fn ($query) => $query->whereNull('review_status')->orWhereNotIn('review_status', ['publishing', 'published']));

        (clone $drafts)->select('id', 'content')->chunkById(100, function ($batch) use ($drafts): void {
            foreach ($batch as $draft) {
                $caption = json_decode($draft->content, true)['caption'] ?? null;
                if (! is_string($caption) || $caption === MarketingBrand::correctCaption($caption)) {
                    continue;
                }

                (clone $drafts)->where('id', $draft->id)->where('content->caption', $caption)
                    ->update(['content->caption' => MarketingBrand::correctCaption($caption)]);
            }
        });
    }

    public function down(): void
    {
        // Preserve corrected captions and subsequent editorial changes.
    }
};
