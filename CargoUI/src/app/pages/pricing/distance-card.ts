import { ChangeDetectionStrategy, Component, inject, signal } from '@angular/core';
import { HttpErrorResponse } from '@angular/common/http';

import { MoneyInput } from '../../shared/money-input';
import { BracketPayload, PricingBracket, TruckCategory } from '../../models/pricing/pricing.model';
import { RateCardService } from '../../services/pricing/pricing.service';
import { Card } from '../../shared/card';
import { Icon } from '../../shared/icon';

import { TableView } from '../../shared/table-view';

@Component({
  selector: 'app-distance-card',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MoneyInput, TableView, Card, Icon],
  template: `
    @if (rows(); as lines) {
      @if (lines.length > 0) {
        <app-card
          heading="Old distance card"
          icon="tag"
          hint="No longer prices trips"
          class="mb-4 block"
        >
          <p class="mb-3 rounded-control bg-cr-warning-bg px-3 py-2 text-[12px] text-cr-warning">
            Trips are priced from the zones below only. These lines are kept so you can see them;
            add the same rates to a zone, then remove them here.
          </p>
          <app-table-view
            #records0
            [rows]="lines"
            [fields]="['label', 'base', 'min_km', 'max_km', 'perKg', 'perKm']"
            label="Search distance rates"
          >
            <div class="overflow-x-auto">
              <table class="w-full border-collapse text-left text-[13px] whitespace-nowrap">
                <thead>
                  <tr class="border-b border-cr-line">
                    <th class="py-2 pr-3 font-semibold">Line</th>
                    <th class="py-2 pr-3 font-semibold">From (km)</th>
                    <th class="py-2 pr-3 font-semibold">To (km)</th>
                    <th class="py-2 pr-3 font-semibold">Truck</th>
                    <th class="py-2 pr-3 text-right font-semibold">Base (₱)</th>
                    <th class="py-2 pr-3 text-right font-semibold">Per km</th>
                    <th class="py-2 pr-3 text-right font-semibold">Per kg</th>
                    <th class="py-2"></th>
                  </tr>
                </thead>
                <tbody>
                  @for (line of records0.page(); track $index) {
                    <tr class="border-b border-cr-line/60">
                      <td class="py-1.5 pr-3">
                        <input
                          [value]="line.label"
                          (input)="edit($index, 'label', $any($event.target).value)"
                          placeholder="100–500 km"
                          [class]="cellClass + ' w-40'"
                        />
                      </td>
                      <td class="py-1.5 pr-3">
                        <input
                          type="number"
                          min="0"
                          [value]="line.min_km"
                          (input)="edit($index, 'min_km', $any($event.target).value)"
                          [class]="cellClass + ' w-24 text-right'"
                        />
                      </td>
                      <td class="py-1.5 pr-3">
                        <input
                          type="number"
                          min="1"
                          placeholder="onwards"
                          [value]="line.max_km ?? ''"
                          (input)="edit($index, 'max_km', $any($event.target).value)"
                          [class]="cellClass + ' w-24 text-right'"
                        />
                      </td>
                      <td class="py-1.5 pr-3">
                        <select
                          [value]="line.truck_category_id ?? ''"
                          (change)="edit($index, 'truck_category_id', $any($event.target).value)"
                          [class]="cellClass + ' w-36'"
                        >
                          <option value="">Any truck</option>
                          @for (category of categories(); track category.id) {
                            @if (category.status === 'active' || category.id === line.truck_category_id) {
                              <option
                                [value]="category.id"
                                [selected]="category.id === line.truck_category_id"
                              >
                                {{ category.name }}
                              </option>
                            }
                          }
                        </select>
                      </td>
                      <td class="py-1.5 pr-3">
                        <input
                          type="text" moneyInput
                          min="0"
                          step="0.01"
                          [moneyValue]="line.base"
                          (moneyEdit)="edit($index, 'base', $event)"
                          [class]="cellClass + ' w-28 text-right'"
                        />
                      </td>
                      <td class="py-1.5 pr-3">
                        <input
                          type="text" moneyInput
                          min="0"
                          step="0.01"
                          [moneyValue]="line.perKm"
                          (moneyEdit)="edit($index, 'perKm', $event)"
                          [class]="cellClass + ' w-24 text-right'"
                        />
                      </td>
                      <td class="py-1.5 pr-3">
                        <input
                          type="text" moneyInput
                          min="0"
                          step="0.01"
                          [moneyValue]="line.perKg"
                          (moneyEdit)="edit($index, 'perKg', $event)"
                          [class]="cellClass + ' w-24 text-right'"
                        />
                      </td>
                      <td class="py-1.5 text-right">
                        <button
                          type="button"
                          aria-label="Remove line"
                          class="h-8 w-8 rounded-control text-cr-ink-muted transition-colors hover:bg-cr-red-bg hover:text-cr-red"
                          (click)="removeLine($index)"
                        >
                          <app-icon name="close" [size]="14" class="mx-auto" />
                        </button>
                      </td>
                    </tr>
                  }
                </tbody>
              </table>
            </div>
          </app-table-view>

          @if (failure(); as message) {
            <p role="alert" class="mt-3 text-[12px] font-medium text-cr-red">{{ message }}</p>
          }

          @if (saved()) {
            <p role="status" class="mt-3 text-[12px] font-medium text-cr-green">Card saved.</p>
          }

          <div class="mt-4 flex items-center gap-2">
            <button
              type="button"
              class="h-9 rounded-control bg-cr-blue px-4 text-[13px] font-semibold text-cr-surface transition-colors hover:bg-cr-blue-hover disabled:opacity-60"
              [disabled]="busy()"
              (click)="save()"
            >
              {{ busy() ? 'Saving…' : 'Save card' }}
            </button>
          </div>
        </app-card>
      }
    }
  `,
})
export class DistanceCard {
  private readonly rateCard = inject(RateCardService);

  protected readonly cellClass =
    'h-8 rounded-control border border-cr-line bg-cr-surface px-2 text-[13px] focus:border-cr-blue focus:outline-none';

  protected readonly rows = signal<EditableLine[] | null>(null);
  protected readonly categories = signal<TruckCategory[]>([]);

  protected readonly busy = signal(false);
  protected readonly saved = signal(false);
  protected readonly failure = signal<string | null>(null);

  constructor() {
    this.load();
  }

  protected removeLine(index: number): void {
    this.rows.set((this.rows() ?? []).filter((_, i) => i !== index));
    this.saved.set(false);
  }

  protected edit(index: number, field: keyof EditableLine, raw: string): void {
    const lines = [...(this.rows() ?? [])];
    const line = { ...lines[index] };

    if (field === 'label') {
      line.label = raw;
    } else if (field === 'truck_category_id') {
      line.truck_category_id = raw === '' ? null : raw;
    } else if (field === 'max_km') {
      line.max_km = raw === '' ? null : Number(raw);
    } else {
      (line as unknown as Record<string, number>)[field] = Number(raw);
    }

    lines[index] = line;
    this.rows.set(lines);
    this.saved.set(false);
  }

  protected save(): void {
    this.busy.set(true);
    this.failure.set(null);
    this.saved.set(false);

    const payload: BracketPayload[] = (this.rows() ?? []).map((line) => ({
      id: line.id,
      label: line.label,
      min_km: Number(line.min_km),
      max_km: line.max_km === null ? null : Number(line.max_km),
      truck_category_id: line.truck_category_id,
      base_cents: Math.round(Number(line.base) * 100),
      per_km_cents: Math.round(Number(line.perKm) * 100),
      per_kg_cents: Math.round(Number(line.perKg) * 100),
      minimum_cents: Math.round(Number(line.minimum) * 100),
    }));

    this.rateCard.saveCard(payload).subscribe({
      next: (envelope) => {
        this.busy.set(false);
        this.saved.set(true);
        this.adopt(envelope.data);
      },
      error: (error: HttpErrorResponse) => {
        this.busy.set(false);
        this.failure.set(this.messageFor(error));
      },
    });
  }

  private load(): void {
    this.rateCard.card().subscribe({
      next: (envelope) => this.adopt(envelope.data),
      error: () => this.failure.set('Could not load the distance card.'),
    });

    this.rateCard.truckCategories().subscribe({
      next: (envelope) => this.categories.set(envelope.data),
      error: () => this.categories.set([]),
    });
  }

  private adopt(brackets: PricingBracket[]): void {
    this.rows.set(
      brackets.map((bracket) => ({
        id: bracket.id,
        label: bracket.label,
        min_km: bracket.min_km ?? 0,
        max_km: bracket.max_km,
        truck_category_id: bracket.truck_category_id,
        base: bracket.base_cents / 100,
        perKm: bracket.per_km_cents / 100,
        perKg: bracket.per_kg_cents / 100,
        minimum: bracket.minimum_cents / 100,
      })),
    );
  }

  private messageFor(error: HttpErrorResponse): string {
    if (error.status === 422) {
      const errors = error.error?.errors as Record<string, string[]> | undefined;

      return (
        Object.values(errors ?? {})[0]?.[0] ?? error.error?.message ?? 'That card was not accepted.'
      );
    }

    if (error.status === 0) return 'Cannot reach the server.';
    if (error.status === 403) return 'This account cannot change the rate card.';

    return error.error?.message ?? `The server refused that request (${error.status}).`;
  }
}

interface EditableLine {
  id: string | null;
  label: string;
  min_km: number;
  max_km: number | null;
  truck_category_id: string | null;
  base: number;
  perKm: number;
  perKg: number;
  minimum: number;
}
