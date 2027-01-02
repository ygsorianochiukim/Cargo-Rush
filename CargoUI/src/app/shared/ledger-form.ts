import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  inject,
  signal,
} from '@angular/core';
import { FormBuilder, FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';

import { MoneyInput } from './money-input';
import { Customer } from '../models/customer/customer.model';
import { allPages } from '../services/shared/all-pages';
import { LedgerEntryPayload, LedgerHelperLine, Truck } from '../models/finance/finance.model';
import { CustomerService } from '../services/customer/customer.service';
import { CrewOption } from '../models/driver/driver.model';
import { DriverService } from '../services/driver/driver.service';
import { FinanceService } from '../services/finance/finance.service';
import { Field } from './field';
import { fmt } from './format';
import { Icon } from './icon';
import { LedgerDialog } from './ledger-dialog';
import { Modal } from './modal';

const MAX_HELPERS = 5;

type HelperLine = FormGroup<{ driver_id: FormControl<string>; salary: FormControl<number> }>;

@Component({
  selector: 'app-ledger-form',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MoneyInput, Modal, Field, Icon, ReactiveFormsModule],
  templateUrl: './ledger-form.html',
})
export class LedgerForm {
  private readonly financeApi = inject(FinanceService);
  private readonly customerApi = inject(CustomerService);
  private readonly driverApi = inject(DriverService);
  private readonly fb = inject(FormBuilder);
  private readonly dialog = inject(LedgerDialog);

  protected readonly open = this.dialog.open;
  protected readonly entry = this.dialog.entry;
  protected readonly truckId = this.dialog.truckId;

  protected readonly saving = signal(false);
  protected readonly editing = computed(() => this.entry() !== null);

  protected readonly trucks = signal<Truck[]>([]);
  protected readonly routes = signal<string[]>([]);

  protected readonly customers = signal<Customer[]>([]);

  private readonly crew = signal<CrewOption[]>([]);
  protected readonly drivers = computed(() => this.crew().filter((d) => d.role === 'driver'));

  protected readonly inputClass =
    'h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-[14px] text-cr-ink placeholder:text-cr-ink-muted focus:border-cr-blue focus:outline-none';

  protected readonly form = this.fb.nonNullable.group({
    truck_id: ['', Validators.required],
    date: ['', Validators.required],
    trip_income: [0, [Validators.required, Validators.min(0)]],
    fuel: [0, [Validators.required, Validators.min(0)]],
    driver_salary: [0, [Validators.required, Validators.min(0)]],
    maintenance: [0, [Validators.required, Validators.min(0)]],
    allowance: [0, [Validators.required, Validators.min(0)]],
    driver_id: [''],
    helpers: this.fb.nonNullable.array<HelperLine>([]),
    customer_id: [''],
    route: [''],
    remarks: [''],
  });

  private readonly values = signal(this.form.getRawValue());

  protected readonly ownerShare = computed(() => (this.entry()?.owner_share_cents ?? 0) / 100);

  protected readonly ownerFuel = computed(() => {
    const id = this.values().truck_id;
    return this.trucks().find(truck => truck.id === id)?.fuel_billed_to_owner
      ?? (this.entry()?.truck_id === id && this.entry()?.fuel_billed_to_owner);
  });

  protected readonly totalExpenses = computed(() => {
    const v = this.values();
    return (
      (this.ownerFuel() ? 0 : Number(v.fuel)) +
      Number(v.driver_salary) +
      this.helperTotal() +
      Number(v.maintenance) +
      Number(v.allowance) +
      this.ownerShare()
    );
  });

  protected readonly helperTotal = computed(() => {
    const entry = this.entry();
    const previousLines = entry?.helpers?.reduce((total, line) => total + line.salary_cents, 0) ?? 0;
    const posted = Math.max(0, (entry?.helper_salary_cents ?? 0) - previousLines) / 100;

    return posted + this.values().helpers.reduce((total, line) => total + Number(line.salary), 0);
  });

  protected readonly maxHelpers = MAX_HELPERS;

  protected get helperLines() {
    return this.form.controls.helpers;
  }

  protected availableFor(index: number): CrewOption[] {
    const v = this.values();
    const taken = new Set(
      v.helpers.filter((_, i) => i !== index).map((line) => line.driver_id).concat(v.driver_id),
    );

    const own = v.helpers[index]?.driver_id;

    return this.crew().filter((d) => !taken.has(d.id) && (d.role === 'helper' || d.id === own));
  }

  protected addHelper(line?: LedgerHelperLine): void {
    this.helperLines.push(
      this.fb.nonNullable.group({
        driver_id: [line?.driver_id ?? ''],
        salary: [line ? line.salary_cents / 100 : 0, [Validators.required, Validators.min(0)]],
      }),
    );
  }

  protected removeHelper(index: number): void {
    this.helperLines.removeAt(index);
  }

  protected readonly net = computed(() => Number(this.values().trip_income) - this.totalExpenses());

  constructor() {
    this.financeApi.trucks().subscribe((trucks) => this.trucks.set(trucks));
    this.financeApi.routes().subscribe((routes) => this.routes.set(routes));
    allPages((query) => this.customerApi.list(query)).subscribe((rows) => this.customers.set(rows));
    allPages((query) => this.driverApi.crew(query)).subscribe((rows) => this.crew.set(rows));

    this.form.valueChanges.subscribe(() => this.values.set(this.form.getRawValue()));

    effect(() => {
      if (!this.open()) return;
      const e = this.entry();
      this.form.reset({
        truck_id: e?.truck_id ?? this.truckId() ?? '',
        date: e?.date ?? new Date().toISOString().slice(0, 10),
        trip_income: e ? e.trip_income_cents / 100 : 0,
        fuel: e ? e.fuel_cents / 100 : 0,
        driver_salary: e ? e.driver_salary_cents / 100 : 0,
        maintenance: e ? e.maintenance_cents / 100 : 0,
        allowance: e ? e.allowance_cents / 100 : 0,
        driver_id: e?.driver_id ?? '',
        customer_id: e?.customer_id ?? '',
        route: e?.route ?? '',
        remarks: e?.remarks ?? '',
      });
      this.helperLines.clear();
      (e?.helpers ?? []).forEach((line) => this.addHelper(line));
      this.values.set(this.form.getRawValue());
    });
  }

  protected errorFor(name: string): string | null {
    const c = this.form.get(name);
    if (!c || c.valid || !(c.touched || c.dirty)) return null;
    if (c.hasError('required')) return 'This field is required.';
    if (c.hasError('min')) return 'Cannot be negative.';
    return 'Check this value.';
  }

  protected reset(): void {
    this.saving.set(false);
    this.form.markAsPristine();
    this.form.markAsUntouched();
  }

  protected submit(): void {
    if (this.form.invalid) {
      this.form.markAllAsTouched();
      return;
    }

    this.saving.set(true);
    const v = this.form.getRawValue();
    const existing = this.entry();
    const cents = (n: number | string) => Math.round(Number(n) * 100);

    const payload: LedgerEntryPayload = {
      truck_id: v.truck_id,
      date: v.date,
      trip_income_cents: cents(v.trip_income),
      fuel_cents: cents(v.fuel),
      driver_salary_cents: cents(v.driver_salary),
      helper_salary_cents: cents(this.helperTotal()),
      maintenance_cents: cents(v.maintenance),
      allowance_cents: cents(v.allowance),
      driver_id: v.driver_id || null,
      helpers: v.helpers.map((line) => ({
        driver_id: line.driver_id || null,
        salary_cents: cents(line.salary),
      })),
      customer_id: v.customer_id || null,
      route: v.route || null,
      remarks: v.remarks || null,
    };

    const request = existing
      ? this.financeApi.update(existing.id, payload)
      : this.financeApi.create(payload);

    request.subscribe({
      next: (saved) => {
        this.saving.set(false);
        this.dialog.announceSaved(saved);
        this.open.set(false);
      },
      error: () => this.saving.set(false),
    });
  }

  protected readonly fmt = fmt;
}
