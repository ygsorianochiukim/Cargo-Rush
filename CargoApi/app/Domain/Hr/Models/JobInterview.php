<?php

declare(strict_types=1);

namespace App\Domain\Hr\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class JobInterview extends Model
{
    use BelongsToCompany;

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = ['id', 'application', 'questions', 'answers', 'assessment', 'decision', 'reviewer_note', 'submitted_at'];

    protected function casts(): array
    {
        return [
            'application' => 'array', 'questions' => 'array', 'answers' => 'array',
            'assessment' => 'array', 'submitted_at' => 'datetime',
        ];
    }

    public function title(): string
    {
        return $this->application['positionTitle'] ?? $this->application['role'];
    }

    public function transcript(): array
    {
        return array_map(fn (array $question, string $answer): array => [
            'competency' => $question['competency'], 'prompt' => $question['prompt'], 'answer' => $answer,
        ], array_slice($this->questions, 0, count($this->answers)), $this->answers);
    }

    public function reference(): string
    {
        return 'CR-'.strtoupper(substr($this->id, 0, 8));
    }
}
