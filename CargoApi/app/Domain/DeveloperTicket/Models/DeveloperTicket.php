<?php

declare(strict_types=1);

namespace App\Domain\DeveloperTicket\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DeveloperTicket extends Model
{
    use BelongsToCompany, HasUlids;

    public const REPLY_STATUSES = ['queued', 'awaiting_reply', 'needs_attention'];

    protected $fillable = [
        'reporter_id', 'reporter_name', 'title', 'description', 'page', 'screenshot_path', 'status',
        'attempt', 'repository', 'pr_number', 'pr_status', 'agent_summary',
    ];

    public function messages(): HasMany
    {
        return $this->hasMany(DeveloperTicketMessage::class);
    }

    public function acceptsReplies(): bool
    {
        return $this->pr_number === null && in_array($this->status, self::REPLY_STATUSES, true);
    }

    public function addAgentMessage(string $body): DeveloperTicketMessage
    {
        return $this->messages()->create(['author' => 'agent', 'author_name' => 'Developer agent', 'body' => $body]);
    }
}
