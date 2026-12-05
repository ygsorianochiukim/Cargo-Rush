<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class MarketingProspect extends Model
{
    use BelongsToCompany, HasUlids;

    protected $fillable = ['domain', 'name', 'source_url', 'sector', 'region', 'email', 'subject', 'body'];

    protected $visible = ['id', 'name', 'domain', 'source_url', 'sector', 'region', 'email', 'subject', 'body', 'status', 'sent_at'];

    protected $attributes = ['status' => 'draft'];

    protected $casts = ['sent_at' => 'immutable_datetime'];
}
