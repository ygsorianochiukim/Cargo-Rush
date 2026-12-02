<?php

declare(strict_types=1);

namespace App\Domain\DeveloperTicket\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DeveloperTicketResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'description' => $this->description,
            'page' => $this->page,
            'reporter_name' => $this->reporter_name,
            'has_screenshot' => $this->screenshot_path !== null,
            'status' => $this->status,
            'accepts_replies' => $this->acceptsReplies(),
            'pr_number' => $this->pr_number,
            'pr_status' => $this->pr_status,
            'pr_url' => $this->pr_number === null ? null : "https://github.com/{$this->repository}/pull/{$this->pr_number}",
            'agent_summary' => $this->agent_summary,
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
