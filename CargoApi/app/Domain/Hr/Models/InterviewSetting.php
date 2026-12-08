<?php

declare(strict_types=1);

namespace App\Domain\Hr\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class InterviewSetting extends Model
{
    use BelongsToCompany;

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'company_id';

    protected $keyType = 'string';

    protected $fillable = ['model', 'api_token', 'interview_enabled', 'review_enabled'];

    protected $hidden = ['api_token'];

    protected $attributes = ['model' => 'gpt-4.1-mini', 'interview_enabled' => false, 'review_enabled' => true];

    protected function casts(): array
    {
        return ['api_token' => 'encrypted', 'interview_enabled' => 'boolean', 'review_enabled' => 'boolean'];
    }

    public static function current(): self
    {
        return self::query()->first() ?? new self;
    }

    public function canInterview(): bool
    {
        return $this->interview_enabled && filled($this->api_token);
    }

    public function canReview(): bool
    {
        return ($this->review_enabled || $this->interview_enabled) && filled($this->api_token);
    }
}
