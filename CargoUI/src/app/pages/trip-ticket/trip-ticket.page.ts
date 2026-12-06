import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { ActivatedRoute, RouterLink } from '@angular/router';

import { TripTicket } from '../../models/trip/trip-ticket.model';
import { TRIP_TYPE_LABELS } from '../../models/trip/trip.model';
import { TripService } from '../../services/trip/trip.service';
import { fmt } from '../../shared/format';
import { FileDelivery, printFile, saveFile } from '../../shared/save-file';
import { Icon } from '../../shared/icon';
import { ErrorState, SkeletonRows } from '../../shared/states';

@Component({
  selector: 'app-trip-ticket',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [Icon, RouterLink, ErrorState, SkeletonRows],
  templateUrl: './trip-ticket.page.html',
})
export class TripTicketPage {
  private readonly trips = inject(TripService);
  private readonly id = inject(ActivatedRoute).snapshot.paramMap.get('trip') ?? '';

  protected readonly ticket = signal<TripTicket | null>(null);
  protected readonly failure = signal<string | null>(null);
  protected readonly saving = signal(false);
  protected readonly pdfError = signal<string | null>(null);
  protected readonly ownerEmailStatus = signal<string | null>(null);

  protected readonly logo = computed(() => this.ticket()?.issuer.logo_url ?? 'brand/logo-mark.png');
  protected readonly tripType = computed(() => TRIP_TYPE_LABELS[this.ticket()?.trip.trip_type ?? 'normal']);

  protected readonly weight = computed(() => {
    const t = this.ticket()?.trip;

    if (!t) return '';

    return [
      t.weight_kg ? `${t.weight_kg.toLocaleString()} kg` : null,
      t.pieces ? `${t.pieces.toLocaleString()} pcs` : null,
    ]
      .filter(Boolean)
      .join(' · ');
  });

  protected readonly legs = computed(() => this.ticket()?.trip.route_legs ?? []);

  protected readonly expenses = [
    'Fuel Refill 1',
    'Fuel Refill 2',
    'Ticket Fees Total',
    'Incidental (Parking/Scales)',
  ];

  constructor() {
    this.trips.ticket(this.id).subscribe({
      next: (ticket) => this.ticket.set(ticket),
      error: () =>
        this.failure.set('Could not load this trip ticket. Check the connection and try again.'),
    });
  }

  protected date(value: string | null): string {
    if (!value) return '';

    return new Date(`${value}T00:00:00`).toLocaleDateString('en-US', {
      month: 'long',
      day: 'numeric',
      year: 'numeric',
    });
  }

  protected amount(cents: number | null): string {
    return cents ? fmt.pesos(cents).replace('₱', '') : '';
  }

  protected stamp(value: string): string {
    return new Date(value).toLocaleString('en-US', {
      month: 'short',
      day: 'numeric',
      year: 'numeric',
      hour: 'numeric',
      minute: '2-digit',
    });
  }

  protected print(): void {
    this.savePdf('print');
  }

  protected savePdf(mode: FileDelivery = 'save'): void {
    const reference = this.ticket()?.trip.reference ?? this.id;

    this.saving.set(true);
    this.pdfError.set(null);
    this.ownerEmailStatus.set(null);

    this.trips.ticketPdf(this.id).subscribe({
      next: (blob) => {
        if (mode === 'print') {
          printFile(blob, () => this.emailOwner());
        } else {
          saveFile(blob, `trip-ticket-${reference}.pdf`);
        }
        this.saving.set(false);
      },
      error: () => {
        this.saving.set(false);
        this.pdfError.set('Could not prepare the PDF. Check the connection and try again.');
      },
    });
  }

  private emailOwner(): void {
    this.trips.emailPrintedTicket(this.id, crypto.randomUUID()).subscribe({
      next: ({ status }) => {
        if (status === 'queued') this.ownerEmailStatus.set('Truck owner email queued.');
        if (status === 'mail_unavailable') this.ownerEmailStatus.set('Truck owner email requires outgoing mail setup.');
      },
      error: () => this.ownerEmailStatus.set('Could not queue the truck owner email.'),
    });
  }
}
