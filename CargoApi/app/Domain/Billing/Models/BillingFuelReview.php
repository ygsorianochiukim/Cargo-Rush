<?php

declare(strict_types=1);

namespace App\Domain\Billing\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BillingFuelReview extends Model
{
    use BelongsToCompany, HasUlids;

    protected $fillable = ['customer_id', 'cutoff_start', 'attachment_id', 'discord_user_id', 'filename', 'rows', 'status', 'uploaded_by', 'approved_by', 'approved_at'];

    protected $hidden = ['company_id', 'attachment_id', 'discord_user_id'];

    protected $attributes = ['status' => 'pending'];

    protected function casts(): array
    {
        return ['rows' => 'array', 'approved_at' => 'datetime'];
    }

    public function changes(): HasMany
    {
        return $this->hasMany(BillingFuelChange::class, 'review_id');
    }
}
