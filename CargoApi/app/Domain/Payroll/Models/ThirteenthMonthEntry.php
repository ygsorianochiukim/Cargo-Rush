<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Models;

use App\Domain\Identity\Models\User;
use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ThirteenthMonthEntry extends Model
{
    use BelongsToCompany, HasUlids;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
