<?php

declare(strict_types=1);

namespace App\Domain\Finance\Jobs;

use App\Domain\Billing\Models\BillingFuelChange;
use App\Domain\Finance\Mail\OwnerDocument;
use App\Domain\Finance\Services\OwnerBillingStatement;
use App\Domain\Finance\Services\OwnerDocumentEmails;
use App\Domain\Finance\Services\OwnerPayablesService;
use App\Domain\Printing\Printables\TripTicketPrintable;
use App\Domain\Printing\Services\PrintRenderer;
use App\Domain\Tenancy\Support\Tenant;
use App\Domain\Trip\Models\Trip;
use App\Domain\Trip\Services\TripTicketService;
use App\Domain\Trucker\Models\Trucker;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use stdClass;
use Throwable;

class SendOwnerDocument implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly string $companyId, public readonly string $deliveryId) {}

    public function handle(Tenant $tenant, OwnerDocumentEmails $emails): void
    {
        $tenant->use($this->companyId, function () use ($tenant, $emails): void {
            if (! $this->query()->where('status', 'queued')->update(['status' => 'sending', 'updated_at' => now()])) {
                return;
            }

            $delivery = $this->query()->first();
            if ($delivery === null) {
                return;
            }

            try {
                if (! $emails->available()) {
                    throw new RuntimeException('Owner email delivery requires an outgoing mail transport.');
                }

                $company = $tenant->company()?->name ?? config('app.name');
                $mail = $delivery->kind === OwnerDocumentEmails::TICKET
                    ? $this->ticket($delivery, $emails, $company)
                    : $this->statement($delivery, $company);

                if ($mail === null) {
                    $this->finish('skipped');

                    return;
                }

                $this->send($delivery, $mail);
                $this->finish('sent');
            } catch (Throwable $exception) {
                $this->finish('failed');

                throw $exception;
            }
        });
    }

    private function send(stdClass $delivery, OwnerDocument $mail): void
    {
        if (config('services.owner_email.transport') !== 'n8n') {
            Mail::to($delivery->recipient)->send($mail);

            return;
        }

        $event = $delivery->kind === OwnerDocumentEmails::TICKET
            ? 'owner.trip_ticket.printed'
            : 'owner.statement.ready';
        $request = Http::acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(30)
            ->withHeaders(['Idempotency-Key' => $this->deliveryId]);
        if ($token = config('services.invoice_email.webhook_token')) {
            $request->withToken($token);
        }

        $response = $request->post(config('services.invoice_email.webhook_url'), $mail->webhookPayload(
            $event,
            $this->deliveryId,
            $delivery->recipient,
        ));
        if (! $response->successful() || $response->json('status') !== 'sent') {
            throw new RuntimeException('The n8n email workflow did not confirm owner document delivery.');
        }
    }

    private function ticket(stdClass $delivery, OwnerDocumentEmails $emails, string $company): ?OwnerDocument
    {
        $trip = Trip::query()->find($delivery->trip_id);
        $owner = $trip === null ? null : $emails->tripOwner($trip);
        if ($owner?->id !== $delivery->trucker_id || $owner->trip_ticket_email !== $delivery->recipient) {
            return null;
        }

        $ticket = app(TripTicketService::class)->build($trip);
        $printable = app(TripTicketPrintable::class);
        $reference = $ticket['trip']['reference'];
        $origin = Str::squish((string) $ticket['trip']['origin']) ?: 'Origin unavailable';
        $destination = Str::squish((string) $ticket['trip']['destination']) ?: 'Destination unavailable';
        $plate = Str::squish((string) $ticket['vehicle']['plate']) ?: 'Unavailable';
        $zone = $trip->pricingZone()->withTrashed()->first();
        $diesel = $trip->diesel_price_cents ?? $this->previousDieselPrice($trip);
        $currency = $trip->currency ?: 'PHP';
        $amount = static fn (?int $cents): string => $cents === null
            ? 'Not recorded'
            : $currency.' '.number_format($cents / 100, 2);
        $details = [
            "Attached is trip ticket {$reference}.\n",
            "Route: {$origin} → {$destination}",
            "Plate number: {$plate}",
            ...($trip->trip_type === 'stock_transfer' ? [] : ['Zone: '.($zone?->code ?: $zone?->name ?: 'Not assigned')]),
            'Driver pay: '.$amount($trip->driver_salary_cents),
            'Helper pay (total): '.$amount($trip->helper_salary_cents),
            'Allowance: '.$amount($ticket['allowance_cents']),
            'Diesel price: '.($diesel === null ? 'Not recorded' : $amount($diesel).' / L'),
            ($diesel === null ? 'Trip rate: ' : 'Diesel rate: ').$amount($trip->price_cents),
        ];
        if ($remarks = Str::squish((string) $ticket['checked']['remarks'])) {
            $details[] = 'Dispatch remarks: '.$remarks;
        }

        $pdf = app(PrintRenderer::class)->document($printable, $printable->data($ticket))->output();

        return new OwnerDocument(
            "Trip ticket {$reference}",
            $owner->name,
            implode("\n", $details),
            $company,
            "trip-ticket-{$reference}.pdf",
            $pdf,
            $owner->trip_ticket_cc_email,
        );
    }

    private function previousDieselPrice(Trip $trip): ?int
    {
        if ($trip->pricing_source !== 'zone' || $trip->price_cents === null) {
            return null;
        }

        $change = BillingFuelChange::query()->where('trip_reference', $trip->reference)
            ->latest()->orderByDesc('id')->first();

        return $change !== null && (int) $change->new_trip_price_cents === $trip->price_cents
            ? (int) $change->diesel_cents
            : null;
    }

    private function statement(stdClass $delivery, string $company): ?OwnerDocument
    {
        $owner = Trucker::query()->find($delivery->trucker_id);
        if ($owner?->billing_email !== $delivery->recipient) {
            return null;
        }

        $start = Carbon::parse($delivery->cutoff_start, 'Asia/Manila');
        $end = Carbon::parse($delivery->cutoff_end, 'Asia/Manila');
        $report = app(OwnerPayablesService::class)->statement($start, $end, $owner->id)['owners'][0] ?? null;
        $cutoff = collect($report['cutoffs'] ?? [])->first(fn (array $row): bool => $row['start'] === $delivery->cutoff_start
            && $row['end'] === $delivery->cutoff_end);
        if ($cutoff === null || ($cutoff['runs_count'] === 0 && $cutoff['costs_cents'] === 0)) {
            return null;
        }

        $period = $start->format('M j, Y').' to '.$end->format('M j, Y');
        $statement = app(OwnerBillingStatement::class);
        $amount = number_format($cutoff['net_cents'] / 100, 2);

        return new OwnerDocument(
            "Statement of Account | {$period}",
            $owner->name,
            "Attached is your Statement of Account for {$period}. It includes {$cutoff['runs_count']} trips and a net amount of PHP {$amount}.",
            $company,
            $statement->filename($report, $cutoff),
            $statement->document($report, $cutoff)->output(),
            $owner->billing_cc_email,
        );
    }

    private function query(): Builder
    {
        return DB::table('owner_document_deliveries')->where('company_id', $this->companyId)->where('id', $this->deliveryId);
    }

    private function finish(string $status): void
    {
        $this->query()->update(['status' => $status, 'updated_at' => now()]);
    }
}
