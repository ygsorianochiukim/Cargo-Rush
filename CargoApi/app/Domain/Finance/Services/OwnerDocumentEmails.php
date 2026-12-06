<?php

declare(strict_types=1);

namespace App\Domain\Finance\Services;

use App\Domain\Finance\Jobs\SendOwnerDocument;
use App\Domain\Tenancy\Models\Company;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trip\Models\Trip;
use App\Domain\Trucker\Models\Trucker;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

class OwnerDocumentEmails
{
    public const TICKET = 'trip_ticket';

    public const STATEMENT = 'statement';

    public function __construct(private readonly Tenant $tenant, private readonly OwnerPayablesService $payables) {}

    public function available(): bool
    {
        if (config('services.owner_email.transport') === 'n8n') {
            return filled(config('services.invoice_email.webhook_url'));
        }

        $mailer = config('mail.default');
        $transport = config("mail.mailers.{$mailer}.transport");

        return in_array($transport, ['smtp', 'ses', 'ses-v2', 'postmark', 'resend', 'sendmail', 'mailgun'], true);
    }

    public function tripOwner(Trip $trip): ?Trucker
    {
        if ($trip->trucker_id !== null) {
            return $trip->truckerVehicle?->trucker_id === $trip->trucker_id ? $trip->trucker : null;
        }

        return $trip->vehicle?->ownerPartner;
    }

    public function queueTicket(Trip $trip, string $printId): string
    {
        $owner = $this->tripOwner($trip);
        if ($owner?->trip_ticket_email === null) {
            return 'no_recipient';
        }

        if (! $this->available()) {
            return 'mail_unavailable';
        }

        $this->queue($owner->id, $owner->trip_ticket_email, self::TICKET, $printId, ['trip_id' => $trip->id]);

        return 'queued';
    }

    public function queueStatements(Carbon $billingDay): void
    {
        if (! $this->available()) {
            return;
        }

        $calendar = $this->payables->calendar();
        $end = $billingDay->copy()->subDays($calendar->releaseLagDays)->startOfDay();
        $period = $calendar->between($end, $end)[0] ?? null;
        if ($period === null || ! $period->end->isSameDay($end)) {
            return;
        }

        $start = $period->start->toDateString();
        $endDate = $end->toDateString();

        foreach (Company::query()->active()->lazyById() as $company) {
            $this->tenant->use($company, function () use ($period, $start, $end, $endDate): void {
                if (! Trucker::query()->whereNotNull('billing_email')->exists()) {
                    return;
                }

                foreach ($this->payables->statement($period->start, $end)['owners'] as $owner) {
                    if ($owner['billing_email'] === null) {
                        continue;
                    }

                    foreach ($owner['cutoffs'] as $cutoff) {
                        if ($cutoff['start'] === $start && $cutoff['end'] === $endDate
                            && ($cutoff['runs_count'] > 0 || $cutoff['costs_cents'] > 0)) {
                            $this->queue($owner['id'], $owner['billing_email'], self::STATEMENT, "{$start}:{$endDate}", [
                                'cutoff_start' => $start,
                                'cutoff_end' => $endDate,
                            ]);
                        }
                    }
                }
            });
        }
    }

    private function queue(string $ownerId, string $email, string $kind, string $reference, array $values): void
    {
        $companyId = $this->tenant->id();
        $subject = $values['trip_id'] ?? $ownerId;
        $id = hash('sha256', implode(':', [$companyId, $kind, $subject, $reference]));
        $created = DB::table('owner_document_deliveries')->insertOrIgnore([
            ...$values,
            'id' => $id,
            'company_id' => $companyId,
            'trucker_id' => $ownerId,
            'recipient' => $email,
            'kind' => $kind,
            'status' => 'queued',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($created) {
            try {
                SendOwnerDocument::dispatch($companyId, $id);
            } catch (Throwable $exception) {
                DB::table('owner_document_deliveries')->where('id', $id)->where('status', 'queued')->delete();

                throw $exception;
            }
        }
    }
}
