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

    public const MOTIONS = ['auto', 'zoom_in', 'zoom_out', 'pan_left', 'pan_right', 'still'];

    public const FACEBOOK_IN_PROGRESS = ['facebook_queued', 'facebook_uploading', 'facebook_processing'];

    protected $fillable = ['brief', 'ideas', 'sources', 'photos'];

    protected $hidden = ['company_id', 'render_id', 'brief', 'facebook_page_id', 'facebook_video_id'];

    protected $casts = [
        'ideas' => 'array', 'sources' => 'array', 'photos' => 'array', 'scenes' => 'array', 'review' => 'array',
        'published_at' => 'immutable_datetime', 'revision' => 'integer', 'idea_index' => 'integer',
    ];

    public function photoVisuals(): array
    {
        return array_map(fn (int $index): string => 'photo-'.($index + 1), array_keys($this->photos ?? []));
    }

    public function sceneRules(): array
    {
        return [
            'scenes' => ['required', 'array', 'list', 'min:3', 'max:5'],
            'scenes.*' => ['required', 'array:caption,visual,motion'],
            'scenes.*.caption' => ['required', 'string', 'max:125'],
            'scenes.*.visual' => ['required', 'in:'.implode(',', [...self::VISUALS, ...$this->photoVisuals()])],
            'scenes.*.motion' => ['sometimes', 'required', 'in:'.implode(',', self::MOTIONS)],
        ];
    }

    public function mediaDirectory(): string
    {
        return "marketing/{$this->company_id}/reels/{$this->id}";
    }

    public function photoDirectory(): string
    {
        return $this->mediaDirectory().'/photos';
    }

    public function renderDirectory(string $renderId): string
    {
        return $this->mediaDirectory().'/'.$renderId;
    }

    public function videoFile(): ?string
    {
        return $this->render_id === null ? null : $this->renderDirectory($this->render_id).'/reel.mp4';
    }
}
