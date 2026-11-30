<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Finance\Models\Expense;
use App\Domain\Finance\Models\ScheduledExpense;
use App\Domain\Notification\Services\NotificationService;
use App\Domain\Shared\Enums\PaySchedule;
use App\Domain\Shared\Enums\Role;
use App\Domain\Shared\Enums\StatusValue;
use App\Domain\Shared\Enums\Tone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class ScheduledExpenseService
{
    public const REMINDER_DAYS = 3;

    public function __construct(private readonly NotificationService $notifications) {}

    public function save(?ScheduledExpense $schedule, array $attributes): ScheduledExpense
    {
        return DB::transaction(function () use ($schedule, $attributes): ScheduledExpense {
            $existing = $schedule !== null;
            $rule = $existing ? ScheduledExpense::query()->lockForUpdate()->findOrFail($schedule->id) : new ScheduledExpense;
            $wasActive = $rule->active;
            $previousDue = $rule->next_due_on?->toDateString();
            $rule->fill($attributes);
            $rule->active ??= true;

            if ($rule->next_due_on->toDateString() !== $previousDue) {
                $rule->due_day = $rule->next_due_on->day;
            }

            $today = $this->today();
            if ($existing && ! $wasActive && $rule->active) {
                while ($rule->next_due_on->toDateString() < $today->toDateString()) {
                    $rule->next_due_on = $this->followingDue($rule);
                }
            }

            $rule->save();
            $this->raiseThrough($rule, $today);

            return $rule->load('category:id,name');
        });
    }

    public function run(): int
    {
        $today = $this->today();
        $raised = 0;

        $due = ScheduledExpense::query()->where('active', true)
            ->whereDate('next_due_on', '<=', $today->addDays(self::REMINDER_DAYS)->toDateString())
            ->lazyById();

        foreach ($due as $schedule) {
            $raised += DB::transaction(fn (): int => $this->raiseThrough(
                ScheduledExpense::query()->lockForUpdate()->findOrFail($schedule->id),
                $today,
            ));
        }

        return $raised;
    }

    private function raiseThrough(ScheduledExpense $rule, CarbonImmutable $today): int
    {
        $count = 0;
        $through = $today->addDays(self::REMINDER_DAYS)->toDateString();

        while ($rule->active && $rule->next_due_on->toDateString() <= $through) {
            $due = $rule->next_due_on->toDateString();
            $exists = Expense::withTrashed()->where('scheduled_expense_id', $rule->id)
                ->whereDate('scheduled_due_on', $due)->exists();

            if (! $exists) {
                Expense::create([
                    'scheduled_expense_id' => $rule->id,
                    'scheduled_due_on' => $due,
                    'category_id' => $rule->category_id,
                    'date' => $due,
                    'payee' => $rule->payee,
                    'amount_cents' => $rule->amount_cents,
                    'currency' => 'PHP',
                    'status' => StatusValue::Pending->value,
                    'is_vatable' => $rule->is_vatable,
                    'pay_schedule' => $rule->interval_months === 1 ? PaySchedule::Monthly->value : null,
                    'note' => $rule->name,
                ]);
                $title = $due < $today->toDateString() ? 'Scheduled expense overdue' : 'Scheduled expense due';
                $this->notifications->pushToRoles(
                    [Role::Administrator, Role::Accountant],
                    'wallet',
                    $title,
                    sprintf('%s · PHP %s · Due %s', $rule->name, number_format($rule->amount_cents / 100, 2), $rule->next_due_on->format('M j, Y')),
                    Tone::Warning,
                );
                $count++;
            }

            $rule->next_due_on = $this->followingDue($rule);
        }

        if ($rule->isDirty('next_due_on')) {
            $rule->save();
        }

        return $count;
    }

    private function followingDue(ScheduledExpense $rule): CarbonImmutable
    {
        $month = $rule->next_due_on->startOfMonth()->addMonths($rule->interval_months);

        return $month->day(min($rule->due_day, $month->daysInMonth));
    }

    private function today(): CarbonImmutable
    {
        return CarbonImmutable::now(BillingCutoff::TIMEZONE)->startOfDay();
    }
}
