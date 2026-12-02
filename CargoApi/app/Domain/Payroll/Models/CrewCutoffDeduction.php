<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Models;

use App\Domain\Hr\Models\Employee;
use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CrewCutoffDeduction extends Model
{
    use BelongsToCompany, HasUlids;

    public const KINDS = ['loan', 'cash_advance', 'other'];

    protected $fillable = ['employee_id', 'period_start', 'period_end', 'kind', 'amount_cents', 'note', 'recorded_by'];

    protected $hidden = ['company_id'];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class)->withTrashed();
    }

    protected function casts(): array
    {
        return ['amount_cents' => 'integer'];
    }
}
