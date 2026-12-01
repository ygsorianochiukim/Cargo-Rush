<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Models;

use App\Domain\Tenancy\Models\Concerns\BelongsToCompany;
use App\Domain\Trip\Models\Trip;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PayRunLineTrip extends Model
{
    use BelongsToCompany, HasUlids;

    protected $fillable = ['pay_run_line_id', 'trip_id', 'employee_id', 'seat', 'salary_cents', 'costed_cents'];

    protected function casts(): array
    {
        return ['salary_cents' => 'integer', 'costed_cents' => 'integer'];
    }

    public function line(): BelongsTo
    {
        return $this->belongsTo(PayRunLine::class, 'pay_run_line_id');
    }

    public function trip(): BelongsTo
    {
        return $this->belongsTo(Trip::class);
    }

    public function currentCostedCents(?string $driverId): int
    {
        if ($this->costed_cents <= 0 || $driverId === null || $this->seat === null) {
            return 0;
        }

        $trip = $this->trip;
        $log = $trip?->deliveryLog;
        $salaryColumn = $this->seat.'_salary_cents';

        if ($log?->posted_truck_id === null || $log->posted_on === null
            || $log->{'posted_'.$salaryColumn} !== $trip->{$salaryColumn}) {
            return 0;
        }

        $share = $trip->crewPayShares()[$driverId] ?? null;

        return ($share['seat'] ?? null) === $this->seat
            ? min($this->costed_cents, (int) $share['salary_cents'])
            : 0;
    }

    public function scopeSettled(Builder $query): Builder
    {
        return $query->whereHas('line.payRun', static fn (Builder $run) => $run
            ->whereIn('status', [PayRun::APPROVED, PayRun::PAID]));
    }
}
