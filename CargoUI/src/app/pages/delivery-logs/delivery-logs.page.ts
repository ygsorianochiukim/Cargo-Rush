import { ChangeDetectionStrategy, Component, DestroyRef, computed, inject, signal } from '@angular/core';
import { HttpErrorResponse } from '@angular/common/http';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { Subscription } from 'rxjs';

import { MoneyInput } from '../../shared/money-input';
import { PaymentSourceService } from '../../services/accounting/payment-source.service';
import { DeliveryService } from '../../services/delivery/delivery.service';
import { IdentityService } from '../../services/identity/identity.service';
import { DeliveryFuelEntry, DeliveryLog } from '../../models/delivery/delivery.model';
import { StatusValue } from '../../models/shared/status.model';
import { statusLabel } from '../../shared/status';
import { Card } from '../../shared/card';
import { Column, DataTable } from '../../shared/data-table';
import { Field } from '../../shared/field';
import { FilterBar, FilterOption } from '../../shared/filter-bar';
import { fmt } from '../../shared/format';
import { Modal } from '../../shared/modal';

import { allPages } from '../../services/shared/all-pages';

@Component({
  selector: 'app-delivery-logs',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MoneyInput, Card, DataTable, Field, FilterBar, Modal, ReactiveFormsModule],
  template: `
    <app-filter-bar
      [options]="filters()"
      [selected]="filter()"
      (select)="filter.set($any($event))" />

    <app-card [padded]="false" class="mt-4 block">
      <app-data-table
        [columns]="columns"
        [billingCutoff]="cutoffFor"
        [rows]="rows()"
        [minWidth]="1200"
        rowAction="Open delivery log"
        emptyIcon="clipboard"
        emptyTitle="No delivery logs match this filter"
        emptyBody="Logs appear here once a trip is dispatched."
        (open)="openFuel($event)" />
    </app-card>

    <app-modal
      [(open)]="fuelOpen"
      title="Delivery log"
      [subtitle]="editing()?.reference ?? undefined"
      icon="fuel"
      size="md"
      [locked]="saving()">
      @if (editing(); as log) {
        @if (log.dispatch_slip_number !== undefined) {
          <section class="mb-4 border-b border-cr-line pb-4">
            @if (canManageTrip()) {
              <app-field label="Dispatch slip number">
                <input type="text" maxlength="60" [formControl]="dispatchSlip" [class]="inputClass" />
              </app-field>
              <button type="button" (click)="saveDispatchSlip()" [disabled]="saving() || dispatchSlip.pristine || dispatchSlip.invalid"
                class="mt-2 rounded-control border border-cr-line px-3 py-1.5 text-sm font-semibold text-cr-blue disabled:opacity-50">
                Save dispatch slip number
              </button>
              @if (dispatchSlipSaved() && dispatchSlip.pristine) {
                <span class="ml-2 text-sm" role="status">Dispatch slip number saved.</span>
              }
            } @else {
              <p>Dispatch slip number: {{ log.dispatch_slip_number ?? 'Not recorded' }}</p>
            }
          </section>
        }
        @if (log.drop_count !== undefined) {
          <section class="mb-4 border-b border-cr-line pb-4">
            @if (canManageTrip() && log.status === 'delivered') {
              <app-field label="Number of drops" [error]="dropCount.invalid ? 'Enter a whole number from 0 to 65,535.' : null">
                <input type="number" min="0" max="65535" step="1" [formControl]="dropCount" [class]="inputClass" />
              </app-field>
              <p class="mt-1 text-xs text-cr-ink-muted">The first 3 drops are included. Each additional drop costs ₱350.</p>
              <button type="button" (click)="saveDrops()" [disabled]="saving() || dropCount.invalid || dropCount.pristine"
                class="mt-2 rounded-control border border-cr-line px-3 py-1.5 text-sm font-semibold text-cr-blue disabled:opacity-50">
                Save number of drops
              </button>
              @if (dropsSaved() && dropCount.pristine) {
                <span class="ml-2 text-sm" role="status">Number of drops saved.</span>
              }
            } @else {
              <p>Number of drops: {{ log.drop_count ?? 'Not recorded' }}</p>
            }
          </section>
        }
        @if (log.stripping_box_count !== undefined) {
          <section class="mb-4 border-b border-cr-line pb-4">
            @if (canManageTrip() && log.status === 'delivered') {
              <form [formGroup]="stripping" (ngSubmit)="saveStripping()">
                <fieldset [disabled]="saving()" class="space-y-3">
                  <label class="flex w-fit items-center gap-2 text-sm font-semibold">
                    <input type="checkbox" formControlName="enabled" class="size-4 accent-cr-blue" />
                    Stripping
                  </label>
                  @if (stripping.controls.enabled.value) {
                    @let boxes = stripping.controls.boxes;
                    @let rate = stripping.controls.rate;
                    <div class="grid gap-3 sm:grid-cols-2">
                      <app-field label="Number of boxes" required
                        [error]="boxes.invalid && (boxes.dirty || boxes.touched) ? 'Enter 1 to 65,535 whole boxes.' : null">
                        <input type="number" min="1" max="65535" step="1" formControlName="boxes" [class]="inputClass + ' cr-num'" />
                      </app-field>
                      <app-field label="Charge per box (PHP)" required
                        [error]="rate.invalid && (rate.dirty || rate.touched) ? 'Enter ₱0.01 to ₱1,000,000 with up to two decimal places.' : null">
                        <input type="text" moneyInput placeholder="0.00" formControlName="rate" [class]="inputClass + ' cr-num'" />
                      </app-field>
                    </div>
                    <p class="flex justify-between gap-2 text-sm" aria-live="polite">
                      Stripping total
                      <strong class="cr-num">{{ stripping.valid ? fmt.pesos(strippingTotal()) : '—' }}</strong>
                    </p>
                  }
                  @if (stripping.controls.enabled.value || log.stripping_box_count != null) {
                    <button type="submit" [disabled]="stripping.pristine || (stripping.controls.enabled.value && stripping.invalid)"
                      class="rounded-control border border-cr-line px-3 py-1.5 text-sm font-semibold text-cr-blue disabled:opacity-50">
                      {{ stripping.controls.enabled.value ? 'Save stripping' : 'Remove stripping' }}
                    </button>
                  }
                  @if (strippingSaved() && stripping.pristine) {
                    <span class="text-sm" role="status">{{ log.stripping_box_count == null ? 'Stripping removed.' : 'Stripping saved.' }}</span>
                  }
                </fieldset>
              </form>
            } @else if (log.stripping_box_count != null && log.stripping_rate_cents != null) {
              <p class="text-sm">Stripping for {{ log.stripping_box_count }} {{ log.stripping_box_count === 1 ? 'box' : 'boxes' }}
                × {{ fmt.pesos(log.stripping_rate_cents) }} = {{ fmt.pesos(log.stripping_box_count * log.stripping_rate_cents) }}</p>
            } @else {
              <p class="text-sm">No stripping recorded.</p>
            }
          </section>
        }
        @if (log.demurrage_minutes !== undefined) {
          <section class="mb-4 border-b border-cr-line pb-4">
            @if (canManageTrip() && log.status === 'delivered') {
              <app-field label="Demurrage hours" [error]="demurrageHours.invalid ? 'Enter nonnegative hours with up to two decimal places.' : null">
                <input type="number" min="0" step="0.01" [formControl]="demurrageHours" [class]="inputClass" />
              </app-field>
              <button type="button" (click)="saveDemurrage()" [disabled]="saving() || demurrageHours.invalid || demurrageHours.pristine"
                class="mt-2 rounded-control border border-cr-line px-3 py-1.5 text-sm font-semibold text-cr-blue disabled:opacity-50">
                Save demurrage hours
              </button>
              @if (demurrageSaved() && demurrageHours.pristine) {
                <span class="ml-2 text-sm" role="status">Demurrage hours saved.</span>
              }
            } @else {
              <p>Demurrage hours: {{ hoursFromMinutes(log.demurrage_minutes) ?? 'Not recorded' }}</p>
            }
          </section>
        }
        <section aria-labelledby="trip-fuel-history" class="space-y-3">
          <div class="flex items-center justify-between gap-3">
            <h3 id="trip-fuel-history" class="text-sm font-semibold">Fuel history</h3>
            @if (canEncode() && log.status === 'delivered' && history() && !formOpen()) {
              <button type="button" class="rounded-control bg-cr-tint px-3 py-1.5 text-sm font-semibold text-cr-blue hover:bg-cr-line"
                (click)="openEntry(null)">Add fuel</button>
            }
          </div>
          @if (fuelSaved()) {
            <p class="text-xs font-semibold text-cr-success" role="status">Fuel saved.</p>
          }
          @if (historyError()) {
            <p class="text-sm text-cr-red" role="alert">Could not load the fuel history.</p>
            <button type="button" class="text-sm font-semibold text-cr-blue" (click)="loadFuelHistory(log)">Retry</button>
          } @else if (history(); as entries) {
            <ul class="divide-y divide-cr-line rounded-control border border-cr-line">
              @for (entry of entries; track entry.id) {
                <li class="flex flex-wrap items-center justify-between gap-2 px-3 py-2 text-sm">
                  <div class="min-w-0 flex-1">
                    <p class="font-semibold">{{ fmt.date(entry.filled_on) }}</p>
                    <p class="text-xs text-cr-ink-muted">
                      {{ entry.paid_by_owner ? 'Paid by owner' : (entry.payment_source_label ?? 'Paid by company') }}
                      @if (entry.litres !== null) { · {{ fmt.litres(entry.litres) }} }
                    </p>
                    @if (entry.recorded_as_expense) {
                      <p class="text-xs text-cr-ink-muted">Previously posted to expenses</p>
                    }
                    @if (entry.receipt_no) { <p class="text-xs text-cr-ink-muted">Receipt {{ entry.receipt_no }}</p> }
                    @if (entry.note) { <p class="mt-1 wrap-break-word text-xs text-cr-ink-muted">{{ entry.note }}</p> }
                  </div>
                  @if (entry.amount_cents !== null) {
                    <span class="cr-num font-semibold">{{ fmt.pesos(entry.amount_cents, log.currency ?? undefined) }}</span>
                  }
                  @if (canEncode() && log.status === 'delivered' && !formOpen() && !entry.recorded_as_expense) {
                    <button type="button" class="rounded-control px-2 py-1 text-xs font-semibold text-cr-blue hover:bg-cr-tint"
                      [attr.aria-label]="'Edit fuel for ' + fmt.date(entry.filled_on)" (click)="openEntry(entry)">Edit</button>
                  }
                </li>
              } @empty {
                <li class="px-3 py-2 text-sm text-cr-ink-muted">No fuel recorded for this trip.</li>
              }
            </ul>
            @if (recordedAmount(); as amount) {
              <p class="text-sm text-cr-ink-muted">
                Recorded fuel total
                <strong class="cr-num ml-1 text-cr-ink">{{ fmt.pesos(amount, log.currency ?? undefined) }}</strong>
              </p>
            }
          } @else {
            <p class="text-sm text-cr-ink-muted">Loading fuel history…</p>
          }

          @if (formOpen()) {
            <form [formGroup]="form" (ngSubmit)="saveFuel()" class="space-y-3 rounded-control border border-cr-line p-3">
              <h4 class="text-sm font-semibold">{{ editingEntry() ? 'Edit fuel entry' : 'Add fuel entry' }}</h4>
              <p class="text-xs text-cr-ink-muted">Company-paid amounts are deducted from the truck owner’s billing on the fill date. If the purchase is also in Fuel Expense, use the same receipt number.</p>
              <app-field label="Fill date">
                <input type="date" formControlName="date" [max]="today" [class]="inputClass" required />
              </app-field>
              <div class="grid grid-cols-2 gap-3">
                <app-field label="Litres" [error]="errorFor('litres')">
                  <input type="number" min="0" max="5000" step="0.01" formControlName="litres" [class]="inputClass + ' cr-num'" />
                </app-field>
                <app-field [label]="'Fuel amount (' + (log.currency ?? 'PHP') + ')'" [error]="errorFor('cost')">
                  <input type="text" moneyInput min="0" max="1000000" step="0.01" formControlName="cost" [class]="inputClass + ' cr-num'" />
                </app-field>
              </div>
              <label class="flex w-fit items-center gap-2 text-sm font-semibold">
                <input type="checkbox" formControlName="owner" class="size-4 accent-cr-blue" />
                Paid by owner
              </label>
              @if (form.controls.owner.value) {
                <p class="text-xs text-cr-ink-muted">This fuel will be marked as paid by the owner and excluded from deductions.</p>
              } @else {
                <app-field label="Paid with">
                  <select formControlName="source" [class]="inputClass">
                    <option value="">Select…</option>
                    @for (option of wallets(); track option.value) {
                      <option [value]="option.value">{{ option.label }}</option>
                    }
                  </select>
                </app-field>
              }
              <app-field label="Receipt number (optional)">
                <input type="text" maxlength="40" formControlName="receipt" [class]="inputClass" />
              </app-field>
              <app-field label="Note (optional)">
                <input type="text" maxlength="255" formControlName="note" [class]="inputClass" />
              </app-field>
              <div class="flex justify-end gap-2">
                <button type="button" class="rounded-control px-3 py-2 text-sm font-semibold hover:bg-cr-tint"
                  [disabled]="saving()" (click)="closeEntry()">Cancel</button>
                <button type="submit" class="rounded-control bg-cr-blue px-3 py-2 text-sm font-semibold text-cr-surface disabled:opacity-60"
                  [disabled]="saving()">{{ saving() ? 'Saving…' : 'Save fuel' }}</button>
              </div>
            </form>
          }
        </section>
      }

      @if (canManageTrip() && editing()?.status === 'delivered') {
        <form [formGroup]="toll" (ngSubmit)="saveToll()" class="mt-4 space-y-3 border-t border-cr-line pt-4">
          <div class="grid gap-3 sm:grid-cols-2">
            <app-field label="Toll (PHP)" [error]="toll.controls.amount.invalid ? 'Enter an amount from 0 to 1,000,000.' : null">
              <input type="text" moneyInput min="0" max="1000000" step="0.01" placeholder="0.00"
                formControlName="amount" [class]="inputClass + ' cr-num'" />
            </app-field>
            <app-field label="Receipt number (optional)">
              <input type="text" formControlName="receipt" maxlength="60" [class]="inputClass" />
            </app-field>
          </div>
          <button type="submit" [disabled]="saving() || toll.invalid || toll.pristine"
            class="rounded-control border border-cr-line px-3 py-1.5 text-[13px] font-semibold text-cr-blue hover:bg-cr-tint disabled:opacity-50">
            {{ editing()?.toll_cents && !toll.controls.amount.value ? 'Remove toll' : 'Save toll' }}
          </button>
          @if (tollSaved() && toll.pristine) {
            <span class="ml-2 text-[13px] text-cr-ink-muted" role="status">Toll updated.</span>
          }
        </form>
        <div class="mt-4 space-y-2">
          @if (editing()?.end_odometer_from_photo) {
            <p class="text-[13px] text-cr-ink-muted">After-trip odometer recorded from the driver’s photo.</p>
          } @else {
            <app-field label="After-trip odometer (km)"
              [error]="odometer.invalid && odometer.dirty ? 'Enter a whole number from 0 to 9,999,999.' : null">
              <input type="number" min="0" max="9999999" step="1" [formControl]="odometer"
                [class]="inputClass + ' cr-num'" />
            </app-field>
            <button type="button" [disabled]="saving() || odometer.invalid || odometer.pristine"
              class="rounded-control border border-cr-line px-3 py-1.5 text-[13px] font-semibold text-cr-blue hover:bg-cr-tint disabled:opacity-50"
              (click)="saveOdometer()">
              Save odometer
            </button>
            @if (odometerSaved()) {
              <span class="ml-2 text-[13px] text-cr-ink-muted" role="status">Odometer saved.</span>
            }
          }
        </div>
      }

      @if (failure(); as message) {
        <p class="mt-3 text-[12px] text-cr-red" role="alert">{{ message }}</p>
      }

      <ng-container modal-footer>
        <button
          type="button"
          class="h-10 rounded-control px-4 text-[14px] font-semibold text-cr-ink transition-colors hover:bg-cr-tint disabled:opacity-50"
          [disabled]="saving()"
          (click)="fuelOpen.set(false)">
          Close
        </button>
      </ng-container>
    </app-modal>
  `,
})
export class DeliveryLogsPage {
  private readonly deliveryApi = inject(DeliveryService);
  private readonly identity = inject(IdentityService);
  private readonly fb = inject(FormBuilder);
  private readonly sources = inject(PaymentSourceService);
  private readonly destroy = inject(DestroyRef);
  private historyRequest?: Subscription;

  private readonly all = signal<DeliveryLog[] | null>(null);

  protected readonly filter = signal<StatusValue | 'all'>('all');

  protected readonly canEncode = computed(() => this.identity.can('delivery.write'));
  protected readonly canManageTrip = computed(() => this.identity.can('trips.manage'));
  protected readonly tollSaved = signal(false);
  protected readonly toll = this.fb.nonNullable.group({
    amount: this.fb.control<number | null>(null, [Validators.min(0), Validators.max(1_000_000)]),
    receipt: ['', Validators.maxLength(60)],
  });

  protected readonly fuelOpen = signal(false);
  protected readonly editing = signal<DeliveryLog | null>(null);
  protected readonly saving = signal(false);
  protected readonly failure = signal<string | null>(null);
  protected readonly dispatchSlip = this.fb.nonNullable.control('', Validators.maxLength(60));
  protected readonly dispatchSlipSaved = signal(false);
  protected readonly dropCount = this.fb.control<number | null>(null, [
    Validators.min(0), Validators.max(65535), Validators.pattern(/^\d+$/),
  ]);
  protected readonly dropsSaved = signal(false);
  protected readonly strippingSaved = signal(false);
  protected readonly stripping = this.fb.nonNullable.group({
    enabled: [false],
    boxes: this.fb.control<number | null>(null, [
      Validators.required, Validators.min(1), Validators.max(65535), Validators.pattern(/^\d+$/),
    ]),
    rate: this.fb.control<number | null>(null, [
      Validators.required, Validators.min(0.01), Validators.max(1_000_000), Validators.pattern(/^\d+(\.\d{1,2})?$/),
    ]),
  });
  protected readonly demurrageHours = this.fb.control<number | null>(null, [
    Validators.min(0), Validators.max(2147483647 / 60), Validators.pattern(/^\d+(\.\d{1,2})?$/),
  ]);
  protected readonly demurrageSaved = signal(false);
  protected readonly odometerSaved = signal(false);
  protected readonly fuelSaved = signal(false);
  protected readonly history = signal<DeliveryFuelEntry[] | null>(null);
  protected readonly recordedAmount = computed(() =>
    (this.history() ?? []).reduce((sum, entry) => sum + (entry.amount_cents ?? 0), 0),
  );
  protected readonly historyError = signal(false);
  protected readonly formOpen = signal(false);
  protected readonly editingEntry = signal<DeliveryFuelEntry | null>(null);

  private readonly fillDate = new Intl.DateTimeFormat('sv-SE', { timeZone: 'Asia/Manila' });
  protected readonly today = this.fillDate.format(new Date());
  protected readonly fmt = fmt;

  protected readonly inputClass =
    'h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-[14px] text-cr-ink placeholder:text-cr-ink-muted focus:border-cr-blue focus:outline-none';

  protected readonly form = this.fb.nonNullable.group({
    date: ['', Validators.required],
    litres: this.fb.control<number | null>(null, [Validators.min(0), Validators.max(5000)]),
    cost: this.fb.control<number | null>(null, [Validators.min(0), Validators.max(1_000_000)]),
    owner: [false],
    source: [''],
    receipt: ['', Validators.maxLength(40)],
    note: ['', Validators.maxLength(255)],
  });
  protected readonly odometer = this.fb.control<number | null>(null, [
    Validators.min(0), Validators.max(9_999_999), Validators.pattern(/^\d+$/),
  ]);

  protected readonly wallets = signal<{ value: string; label: string }[]>([]);

  constructor() {
    allPages((page) => this.deliveryApi.list(page)).subscribe((rows) => this.all.set(rows));

    if (this.canEncode()) {
      this.sources.options().subscribe({ next: (rows) => this.wallets.set(rows), error: () => {} });
    }
  }

  protected readonly filters = computed<FilterOption[]>(() => {
    const rows = this.all() ?? [];
    const seen = [...new Set(rows.map((r) => r.status))];
    return [
      { value: 'all', label: 'All', count: rows.length },
      ...seen.map((s) => ({
        value: s,
        label: statusLabel(s),
        count: rows.filter((r) => r.status === s).length,
      })),
    ];
  });

  protected readonly rows = computed(() => {
    const rows = this.all();
    if (rows === null) return null;
    const f = this.filter();
    return f === 'all' ? rows : rows.filter((r) => r.status === f);
  });

  protected readonly cutoffFor = (log: DeliveryLog) => log.billing_cutoff;

  protected readonly columns: Column<DeliveryLog>[] = [
    { label: 'Reference', kind: 'strong', value: (l) => l.reference,
      sub: (l) => l.dispatch_slip_number ? `Dispatch slip ${l.dispatch_slip_number}` : null },
    { label: 'Customer', value: (l) => l.customer,
      sub: (l) => l.drop_count == null ? null : `${l.drop_count} ${l.drop_count === 1 ? 'drop' : 'drops'}` },
    { label: 'Driver', value: (l) => l.driver_name, sub: (l) => (l.helper_names.length > 0 ? l.helper_names.join(', ') : 'No helper') },
    {
      label: 'Delivered',
      kind: 'num',
      value: (l) => fmt.dateTime(l.delivered_at),
      date: (l) => l.delivered_at,
    },
    { label: 'Proof of delivery', kind: 'muted', value: (l) => l.pod_ref ?? 'Not uploaded' },
    { label: 'After-trip odometer', kind: 'num', value: (l) => l.end_odometer_km == null ? null : fmt.km(l.end_odometer_km) },
    { label: 'Fuel used', kind: 'num', value: (l) => (l.fuel_litres === null ? '—' : `${l.fuel_litres} L`) },
    { label: 'Fuel payment', value: (l) => l.fuel_paid_by_owner ? 'Owner-paid fuel recorded' : null },
    { label: 'Toll', kind: 'num', value: (l) => l.toll_cents ? fmt.pesos(l.toll_cents) : null,
      sub: (l) => l.toll_receipt_no ?? '' },
    { label: 'Status', kind: 'status', status: (l) => l.status },
  ];

  protected openFuel(log: DeliveryLog): void {
    this.editing.set(log);
    this.closeEntry();
    this.failure.set(
      log.status === 'delivered' ? null : 'Record fuel, toll and the ending odometer after delivery.',
    );
    this.dispatchSlip.reset(log.dispatch_slip_number ?? '');
    this.dispatchSlipSaved.set(false);
    this.dropCount.reset(log.drop_count ?? null);
    this.dropsSaved.set(false);
    this.resetStripping(log);
    this.strippingSaved.set(false);
    this.demurrageHours.reset(this.hoursFromMinutes(log.demurrage_minutes));
    this.demurrageSaved.set(false);
    this.odometer.reset(log.end_odometer_km ?? null);
    this.resetToll(log);
    this.tollSaved.set(false);
    this.odometerSaved.set(false);
    this.fuelSaved.set(false);
    this.loadFuelHistory(log);
    this.fuelOpen.set(true);
  }

  protected loadFuelHistory(log: DeliveryLog): void {
    this.historyRequest?.unsubscribe();
    this.history.set(null);
    this.historyError.set(false);
    this.historyRequest = this.deliveryApi.fuelHistory(log.id).pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: (entries) => this.history.set(entries),
      error: () => this.historyError.set(true),
    });
  }

  protected openEntry(entry: DeliveryFuelEntry | null): void {
    const log = this.editing();
    if (log?.status !== 'delivered' || !this.canEncode() || this.saving() || entry?.recorded_as_expense) return;

    this.editingEntry.set(entry);
    this.failure.set(null);
    this.fuelSaved.set(false);
    this.form.reset({
      date: entry?.filled_on ?? (log.delivered_at ? this.fillDate.format(new Date(log.delivered_at)) : this.today),
      litres: entry?.litres ?? null,
      cost: entry?.amount_cents == null ? null : entry.amount_cents / 100,
      owner: entry?.paid_by_owner ?? false,
      source: entry?.payment_source_id ?? '',
      receipt: entry?.receipt_no ?? '',
      note: entry?.note ?? '',
    });
    this.formOpen.set(true);
  }

  protected closeEntry(): void {
    this.formOpen.set(false);
    this.editingEntry.set(null);
    this.failure.set(null);
  }

  protected errorFor(name: 'litres' | 'cost'): string | null {
    const c = this.form.controls[name];
    if (c.valid || !(c.touched || c.dirty)) return null;
    return name === 'litres' ? 'Enter 0 to 5,000 litres.' : 'Enter an amount from 0 to 1,000,000.';
  }

  private resetToll(log: DeliveryLog): void {
    this.toll.reset({ amount: log.toll_cents == null ? null : log.toll_cents / 100, receipt: log.toll_receipt_no ?? '' });
  }

  protected saveToll(): void {
    const log = this.editing();
    if (log?.status !== 'delivered' || !this.canManageTrip() || this.saving() || this.toll.invalid || this.toll.pristine) return;
    const { amount, receipt } = this.toll.getRawValue();
    const cents = Math.round((amount ?? 0) * 100);
    if (!cents && receipt.trim() && !log.toll_cents) {
      this.failure.set('Enter a toll amount for this receipt.');
      return;
    }
    this.failure.set(null);
    this.saving.set(true);
    this.deliveryApi.saveToll(log.id, cents || null, cents ? receipt.trim() || null : null).subscribe({
      next: (saved) => {
        this.all.update((rows) => rows?.map((row) => row.id === saved.id ? saved : row) ?? null);
        this.editing.set(saved);
        this.resetToll(saved);
        this.tollSaved.set(true);
        this.saving.set(false);
      },
      error: (error: HttpErrorResponse) => {
        this.failure.set(error.error?.message ?? 'Could not save the toll.');
        this.saving.set(false);
      },
    });
  }

  protected hoursFromMinutes(minutes: number | null | undefined): number | null {
    return minutes == null ? null : Number((minutes / 60).toFixed(2));
  }

  protected saveDispatchSlip(): void {
    const log = this.editing();
    if (log?.dispatch_slip_number === undefined || !this.canManageTrip() || this.saving() || this.dispatchSlip.invalid) return;
    this.saving.set(true);
    this.failure.set(null);
    this.deliveryApi.saveDispatchSlip(log.id, this.dispatchSlip.value.trim() || null).subscribe({
      next: (saved) => {
        this.all.update((rows) => rows?.map((row) => row.id === saved.id ? saved : row) ?? null);
        this.editing.set(saved);
        this.dispatchSlip.reset(saved.dispatch_slip_number ?? '');
        this.dispatchSlipSaved.set(true);
        this.saving.set(false);
      },
      error: (error: HttpErrorResponse) => {
        this.failure.set(error.error?.message ?? 'Could not save the dispatch slip number.');
        this.saving.set(false);
      },
    });
  }

  protected saveDrops(): void {
    const log = this.editing();
    if (log?.drop_count === undefined || log.status !== 'delivered' || !this.canManageTrip() || this.dropCount.invalid || this.saving()) return;
    this.saving.set(true);
    this.failure.set(null);
    this.deliveryApi.saveDrops(log.id, this.dropCount.value).subscribe({
      next: (saved) => {
        this.all.update((rows) => rows?.map((row) => row.id === saved.id ? saved : row) ?? null);
        this.editing.set(saved);
        this.dropCount.reset(saved.drop_count ?? null);
        this.dropsSaved.set(true);
        this.saving.set(false);
      },
      error: (error: HttpErrorResponse) => {
        this.failure.set(error.error?.message ?? 'Could not save the number of drops.');
        this.saving.set(false);
      },
    });
  }

  private resetStripping(log: DeliveryLog): void {
    this.stripping.reset({
      enabled: log.stripping_box_count != null,
      boxes: log.stripping_box_count ?? null,
      rate: log.stripping_rate_cents == null ? null : log.stripping_rate_cents / 100,
    });
  }

  protected strippingTotal(): number {
    const { boxes, rate } = this.stripping.getRawValue();
    return (boxes ?? 0) * Math.round((rate ?? 0) * 100);
  }

  protected saveStripping(): void {
    const log = this.editing();
    const { enabled, boxes, rate } = this.stripping.getRawValue();
    if (log?.stripping_box_count === undefined || log.status !== 'delivered' || !this.canManageTrip() ||
        this.saving() || this.stripping.pristine || (enabled && this.stripping.invalid)) return;

    this.saving.set(true);
    this.failure.set(null);
    this.deliveryApi.saveStripping(log.id, enabled ? boxes : null, enabled && rate != null ? Math.round(rate * 100) : null).subscribe({
      next: (saved) => {
        this.all.update((rows) => rows?.map((row) => row.id === saved.id ? saved : row) ?? null);
        this.editing.set(saved);
        this.resetStripping(saved);
        this.strippingSaved.set(true);
        this.saving.set(false);
      },
      error: (error: HttpErrorResponse) => {
        this.failure.set(error.error?.message ?? 'Could not save stripping.');
        this.saving.set(false);
      },
    });
  }

  protected saveDemurrage(): void {
    const log = this.editing();
    if (log?.demurrage_minutes === undefined || log.status !== 'delivered' || !this.canManageTrip() || this.demurrageHours.invalid || this.saving()) return;
    this.saving.set(true);
    this.failure.set(null);
    const hours = this.demurrageHours.value;
    this.deliveryApi.saveDemurrage(log.id, hours === null ? null : Math.round(hours * 60)).subscribe({
      next: (saved) => {
        this.all.update((rows) => rows?.map((row) => row.id === saved.id ? saved : row) ?? null);
        this.editing.set(saved);
        this.demurrageHours.reset(this.hoursFromMinutes(saved.demurrage_minutes));
        this.demurrageSaved.set(true);
        this.saving.set(false);
      },
      error: (error: HttpErrorResponse) => {
        this.failure.set(error.error?.message ?? 'Could not save demurrage hours.');
        this.saving.set(false);
      },
    });
  }

  protected saveOdometer(): void {
    const log = this.editing();
    if (!log || !this.canManageTrip() || log.end_odometer_from_photo ||
        log.status !== 'delivered' || this.odometer.invalid || this.saving()) return;

    this.saving.set(true);
    this.failure.set(null);
    this.odometerSaved.set(false);
    this.deliveryApi.recordOdometer(log.id, this.odometer.value).subscribe({
      next: (saved) => {
        this.all.update((rows) => rows?.map((row) => row.id === saved.id ? saved : row) ?? null);
        this.editing.set(saved);
        this.odometer.reset(saved.end_odometer_km);
        this.odometerSaved.set(true);
        this.saving.set(false);
      },
      error: (error: HttpErrorResponse) => {
        this.failure.set(error.error?.errors?.end_odometer_km?.[0] ?? error.error?.message ?? 'Could not save the odometer.');
        this.saving.set(false);
      },
    });
  }

  protected saveFuel(): void {
    const log = this.editing();
    if (log?.status !== 'delivered' || !this.canEncode() || !this.formOpen() || this.saving()) return;

    if (this.form.invalid) {
      this.form.markAllAsTouched();
      return;
    }

    const raw = this.form.getRawValue();
    if (!raw.owner && !raw.litres && !raw.cost) {
      this.failure.set('Enter the litres or fuel amount.');
      return;
    }

    this.saving.set(true);
    this.failure.set(null);

    this.deliveryApi
      .saveFuelEntry(log.id, {
        filled_on: raw.date,
        litres: raw.litres,
        amount_cents: raw.cost === null ? null : Math.round(raw.cost * 100),
        paid_by_owner: raw.owner,
        payment_source_id: raw.owner ? null : raw.source || null,
        receipt_no: raw.receipt.trim() || null,
        note: raw.note.trim() || null,
      }, this.editingEntry())
      .subscribe({
        next: (saved) => {
          this.saving.set(false);
          this.all.update((rows) => rows?.map((r) => (r.id === saved.id ? saved : r)) ?? null);
          this.editing.set(saved);
          this.closeEntry();
          this.loadFuelHistory(saved);
          this.fuelSaved.set(true);
        },
        error: (error: HttpErrorResponse) => {
          this.saving.set(false);
          this.failure.set(
            error.error?.errors?.litres?.[0] ?? error.error?.errors?.amount_cents?.[0] ??
              error.error?.errors?.filled_on?.[0] ?? error.error?.errors?.payment_source_id?.[0] ??
              error.error?.errors?.fuel_litres?.[0] ??
              error.error?.message ??
              `The server refused that request (${error.status}).`,
          );
        },
      });
  }
}
