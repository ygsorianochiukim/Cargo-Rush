<?php

declare(strict_types=1);

namespace App\Domain\Finance\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ScheduledExpense extends Model
{
    use BelongsToCompany, HasUlids;

    protected $attributes = ['is_vatable' => false, 'active' => true];

    protected $fillable = [
        'category_id', 'name', 'payee', 'amount_cents', 'is_vatable',
        'interval_months', 'due_day', 'next_due_on', 'active',
    ];

    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'is_vatable' => 'boolean',
            'interval_months' => 'integer',
            'due_day' => 'integer',
            'next_due_on' => 'immutable_date',
            'active' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ExpenseCategory::class, 'category_id');
    }
}
