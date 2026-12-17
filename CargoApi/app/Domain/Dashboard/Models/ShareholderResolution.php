<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ShareholderResolution extends Model
{
    use BelongsToCompany, HasUlids;

    public const PENDING = 'pending';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public const PUBLISHED = 'published';

    public const PUBLIC_STATUSES = [self::APPROVED, self::PUBLISHED];

    public const DOCUMENT_KINDS = ['document', 'document_updated'];

    public const NOTICE_TYPES = [
        'memo' => 'memo',
        'memo_updated' => 'memo',
        'announcement' => 'announcement',
        'announcement_updated' => 'announcement',
    ];

    public const KINDS = [
        'document' => 'New document',
        'document_updated' => 'Document updated',
        'memo' => 'New memo',
        'memo_updated' => 'Memo updated',
        'announcement' => 'New announcement',
        'announcement_updated' => 'Announcement updated',
        'register' => 'Shareholder register update',
        'cash_report' => 'Cash flow report update',
        'cash_account' => 'Cash flow account update',
        'share_offer' => 'Share offer update',
        'share_purchase' => 'Share purchase decision',
    ];

    protected $casts = [
        'payload' => 'array',
        'decided_at' => 'datetime',
    ];

    public function number(): string
    {
        return sprintf('SR-%d-%04d', $this->year, $this->sequence);
    }

    public function revision(): HasOne
    {
        return $this->hasOne(self::class, 'supersedes_id');
    }
}
