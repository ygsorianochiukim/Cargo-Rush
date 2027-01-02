<?php

declare(strict_types=1);

namespace App\Domain\Payroll\Services;

use App\Domain\Hr\Models\Employee;
use App\Domain\Payroll\Models\PayRun;
use App\Domain\Payroll\Models\PayRunLine;
use App\Domain\Payroll\Models\ThirteenthMonthEntry;
use App\Domain\Shared\Enums\PayBasis;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ThirteenthMonthRegister
{
    public const TIMEZONE = 'Asia/Manila';

    public static function benefit(int $basic): int
    {
        // Round up a fractional cent so the amount never falls below one twelfth.
        return intdiv(max(0, $basic) + 11, 12);
    }

    public function rows(int $year, ?string $employeeId = null): Collection
    {
        $this->checkYear($year);
        $entries = ThirteenthMonthEntry::query()->where('year', $year)
            ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))
            ->with('author:id,name')->orderByDesc('created_at')->orderByDesc('id')->get()->groupBy('employee_id');
        // A late trip can first appear on a run entirely in the following year.
        $start = Carbon::create($year, 1, 1, 0, 0, 0, self::TIMEZONE);
        $dates = [$start->copy()->utc(), $start->copy()->endOfYear()->utc()];
        $lines = PayRunLine::query()
            ->whereHas('payRun', fn ($q) => $q->whereIn('status', [PayRun::APPROVED, PayRun::PAID, PayRun::DRAFT]))
            ->where(fn ($q) => $q
                ->whereHas('payRun', fn ($run) => $run->where('period_start', '<=', "$year-12-31")->where('period_end', '>=', "$year-01-01"))
                ->orWhere(fn ($late) => $late->where('pay_basis', PayBasis::PerTrip->value)
                    ->whereHas('tripLinks.trip', fn ($trip) => $trip->where(fn ($t) => $t
                        ->whereHas('deliveryLog', fn ($log) => $log->whereBetween('delivered_at', $dates))
                        ->orWhere(fn ($fallback) => $fallback->whereBetween('scheduled_at', $dates)
                            ->whereDoesntHave('deliveryLog', fn ($log) => $log->whereNotNull('delivered_at')))))))
            ->when($employeeId, fn ($q) => $q->where('employee_id', $employeeId))
            ->where('basic_cents', '>', 0)->with('payRun')->get();
        $lines->filter(fn ($line) => $line->pay_basis === PayBasis::PerTrip)
            ->load(['tripLinks.trip:id,scheduled_at', 'tripLinks.trip.deliveryLog:id,trip_id,delivered_at']);
        $byEmployee = $lines->groupBy('employee_id');

        return Employee::withTrashed()
            ->when($employeeId, fn ($q) => $q->whereKey($employeeId))
            ->where(fn ($q) => $q->whereNull('hired_on')->orWhere('hired_on', '<=', "$year-12-31")
                ->orWhereIn('id', $byEmployee->keys())->orWhereIn('id', $entries->keys()))
            ->orderBy('last_name')->orderBy('first_name')->get()
            ->map(function (Employee $employee) use ($byEmployee, $entries, $year): array {
                $history = $entries->get($employee->id, collect());
                $latest = $history->first();
                $periods = $byEmployee->get($employee->id, collect())
                    ->map(fn (PayRunLine $line) => $this->period($line, $year))->sortBy('end')->values();
                $basic = $periods->where('draft', false)->sum('basic_cents');
                $adjustment = (int) ($latest?->adjustment_cents ?? 0);
                $outside = (int) ($latest?->outside_cents ?? 0);
                $paid = $outside + $history->sum('gross_cents');
                $gross = self::benefit($basic + $adjustment);

                return [
                    'id' => $employee->id, 'name' => $employee->fullName(), 'employee_no' => $employee->employee_no,
                    'position' => $employee->position, 'hired_on' => $employee->hired_on?->toDateString(),
                    'active' => $employee->isActive() && ! $employee->trashed(),
                    'crew_basic_cents' => $periods->where('draft', false)->where('crew', true)->sum('basic_cents'),
                    'crew' => $employee->driver_id !== null,
                    'basic_cents' => $basic, 'draft_cents' => $periods->where('draft', true)->sum('basic_cents'),
                    'adjustment_cents' => $adjustment, 'outside_cents' => $outside, 'note' => $latest?->note,
                    'earned_cents' => $gross, 'paid_cents' => $paid, 'balance_cents' => $gross - $paid,
                    'reviewed' => $latest !== null && (int) $latest->basic_cents === $basic,
                    'version' => $latest?->id, 'periods' => $periods,
                    'history' => $history->map(fn ($e) => [
                        'id' => $e->id, 'at' => $e->created_at->toIso8601String(), 'author' => $e->author?->name,
                        'basic_cents' => $e->basic_cents, 'adjustment_cents' => $e->adjustment_cents,
                        'outside_cents' => $e->outside_cents, 'note' => $e->note,
                        'gross_cents' => $e->gross_cents, 'withheld_cents' => $e->withheld_cents,
                        'funding_source' => $e->funding_source, 'budget_subcategory' => $e->budget_subcategory,
                    ])->values(),
                ];
            })->sortBy([['balance_cents', 'desc'], ['draft_cents', 'desc'], ['active', 'desc']])->values();
    }

    public function checkYear(int $year): void
    {
        abort_unless($year >= 1900 && $year <= now(self::TIMEZONE)->year, 422, 'Choose a current or past year.');
    }

    private function period(PayRunLine $line, int $year): array
    {
        $run = $line->payRun;
        $amount = $run->period_end->year === $year ? $line->basic_cents : 0;
        $split = null;
        if ($run->period_start->year !== $year || $run->period_end->year !== $year) {
            $split = 'review';
        }
        if ($line->pay_basis === PayBasis::PerTrip && $line->tripLinks->isNotEmpty()) {
            $shares = $line->tripLinks;
            $years = $shares->map(fn ($s) => ($s->trip?->deliveryLog?->delivered_at ?? $s->trip?->scheduled_at)
                ?->copy()->timezone(self::TIMEZONE)->year);
            // Only split when all trip dates and shares reconcile to the frozen payroll line.
            // Otherwise show the cutoff in both years, counting it once by end date.
            if (! $years->containsStrict(null) && ! $shares->containsStrict('salary_cents', null)
                && $shares->sum('salary_cents') === $line->basic_cents) {
                $amount = $shares->filter(fn ($s, $i) => $years[$i] === $year)->sum('salary_cents');
                if ($split || $amount !== $line->basic_cents) {
                    $split = 'trips';
                }
            } elseif ($years->contains(fn ($y) => $y && $y !== $year)) {
                $split = 'review';
            }
        }

        return [
            'reference' => $run->reference, 'crew' => $run->isCrewRun(), 'scope' => $run->scope()->label(),
            'start' => $run->period_start->toDateString(), 'end' => $run->period_end->toDateString(),
            'draft' => $run->isDraft(), 'basic_cents' => $amount, 'split' => $split, 'full_cents' => $line->basic_cents,
        ];
    }
}
