<?php

declare(strict_types=1);

namespace App\Domain\Dashboard\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

class ShareholderDocument extends Model
{
    use BelongsToCompany, HasUlids;

    public const COMPANIES = [
        'cargo_rush' => 'Cargo Rush',
        'eisenlink' => 'Eisenlink',
    ];

    public const BOTH_COMPANIES = 'both';

    public const CATEGORIES = [
        'permits' => 'Permits & licenses',
        'corporate' => 'Corporate records',
        'financial' => 'Financial reports',
        'contracts' => 'Contracts & agreements',
        'other' => 'Other documents',
    ];

    protected $fillable = ['document_company', 'category', 'title', 'path', 'storage_disk', 'mime_type', 'uploaded_by'];

    public function scopeVisibleInCompanies(Builder $query, array $companies): Builder
    {
        return $query->whereIn('document_company', $companies === [] ? [] : [...$companies, self::BOTH_COMPANIES]);
    }
}
