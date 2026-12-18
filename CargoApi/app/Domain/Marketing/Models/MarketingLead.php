<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MarketingLead extends Model
{
    use BelongsToCompany, HasUlids;

    public const STATUSES = ['new', 'contacted', 'qualified', 'won', 'lost'];

    protected $attributes = ['status' => 'new'];

    protected $fillable = ['channel', 'event_key', 'marketing_draft_id', 'reference',
        'status', 'contact_name', 'email', 'phone', 'notes', 'website_form', 'quote_details'];

    protected $visible = ['id', 'channel', 'reference', 'created_at', 'website_form'];

    protected function casts(): array
    {
        return [
            'quote_details' => 'array',
            'quote_pricing' => 'array',
            'quote_revision' => 'integer',
            'quote_delivery' => 'array',
        ];
    }

    public function draft(): BelongsTo
    {
        return $this->belongsTo(MarketingDraft::class, 'marketing_draft_id');
    }
}
