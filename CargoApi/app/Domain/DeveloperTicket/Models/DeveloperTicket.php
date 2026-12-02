<?php

declare(strict_types=1);

namespace App\Domain\DeveloperTicket\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class DeveloperTicket extends Model
{
    use BelongsToCompany, HasUlids;

    protected $fillable = [
        'reporter_id', 'reporter_name', 'title', 'description', 'page', 'screenshot_path', 'status',
        'attempt', 'repository', 'pr_number', 'pr_status', 'agent_summary',
    ];
}
