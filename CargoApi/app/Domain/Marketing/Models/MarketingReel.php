<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class MarketingReel extends Model
{
    use BelongsToCompany, HasUlids;

    public const VISUALS = ['highway', 'depot', 'provincial'];

    protected $fillable = ['brief', 'ideas', 'sources'];

    protected $hidden = ['company_id', 'render_id', 'brief'];

    protected $casts = [
        'ideas' => 'array', 'sources' => 'array', 'scenes' => 'array', 'review' => 'array',
        'published_at' => 'immutable_datetime', 'revision' => 'integer', 'idea_index' => 'integer',
    ];

    public static function sceneRules(): array
    {
        return [
            'scenes' => ['required', 'array', 'list', 'min:3', 'max:5'],
            'scenes.*' => ['required', 'array:caption,visual'],
            'scenes.*.caption' => ['required', 'string', 'max:125'],
            'scenes.*.visual' => ['required', 'in:'.implode(',', self::VISUALS)],
        ];
    }

    public function renderDirectory(string $renderId): string
    {
        return "marketing/{$this->company_id}/reels/{$this->id}/{$renderId}";
    }
}
