<?php

declare(strict_types=1);

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Support\BillingCutoff;
use App\Domain\Identity\Models\User;
use App\Domain\Notification\Services\NotificationService;
use App\Domain\Shared\Enums\Tone;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use Carbon\CarbonImmutable;

class ScheduledBillingNotifications
{
    public function __construct(
        private readonly BillingCutoffReminders $reminders,
        private readonly NotificationService $notifications,
        private readonly Tenant $tenant,
    ) {}

    public function sendDue(): void
    {
        $day = now(BillingCutoff::TIMEZONE)->toDateString();
        foreach (Company::query()->active()->lazyById() as $company) {
            $this->tenant->use($company, function () use ($day): void {
                $reminders = $this->reminders->forDay($day, includePayments: false);
                if ($reminders === []) {
                    return;
                }

                $recipients = User::query()->with('roleRecord.permissions')->lazyById()
                    ->filter(static fn (User $user): bool => ($user->roleRecord?->isActive() ?? true)
                        && $user->hasPermission('billing.manage')
                        && $user->hasPermission('billing.view')
                        && $user->hasPermission('notifications.view'));
                foreach ($recipients as $user) {
                    foreach ($reminders as $reminder) {
                        $count = $reminder['invoice_count'];
                        $start = CarbonImmutable::parse($reminder['start'])->format('M j, Y');
                        $end = CarbonImmutable::parse($reminder['end'])->format('M j, Y');
                        $deadline = CarbonImmutable::parse($reminder['billing_to'])->format('M j, Y');
                        $invoices = $count === 1 ? 'trip invoice is' : 'trip invoices are';
                        $this->notifications->push(
                            'calendar',
                            $day === $reminder['billing_to'] ? 'Billing due today' : 'Billing window is open',
                            "$count $invoices awaiting billing for $start to $end. Billing closes $deadline (Manila time).",
                            Tone::Warning,
                            $user->id,
                            eventKey: $reminder['id'].':'.$day,
                            actionUrl: '/billing?'.http_build_query([
                                'cutoff' => $reminder['start'],
                                'customer_id' => $reminder['customer_id'] ?? null,
                            ]),
                        );
                    }
                }
            });
        }
    }
}
