import {
  ChangeDetectionStrategy,
  Component,
  computed,
  DestroyRef,
  effect,
  inject,
  linkedSignal,
  signal,
  viewChild,
} from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router } from '@angular/router';
import { catchError, forkJoin, map, of } from 'rxjs';

import { MoneyInput } from '../../shared/money-input';
import { BillingService, InvoiceReprintFormat, invoiceReprintFormat } from '../../services/billing/billing.service';
import { IdentityService } from '../../services/identity/identity.service';
import { AwaitingDeliveryTrip, BillingCutoff, Invoice } from '../../models/billing/billing.model';
import { cutoffDate, cutoffRange } from '../../shared/billing-cutoff';
import { Card } from '../../shared/card';
import { Column, DataTable } from '../../shared/data-table';
import { FilterBar, FilterOption } from '../../shared/filter-bar';
import { fmt } from '../../shared/format';
import { Icon } from '../../shared/icon';
import { Modal } from '../../shared/modal';
import { PaymentDialog } from '../../shared/payment-dialog';
import { invoiceAccounts, invoiceSpec } from '../../services/billing/billing.form';
import { RecordDialog } from '../../shared/record-dialog';
import { recordList } from '../../shared/record-list';
import { ErrorState } from '../../shared/states';
import { statusLabel } from '../../shared/status';
import { FileDelivery, printFile, saveDownload } from '../../shared/save-file';
import { BillingFuel } from './billing-fuel';
import { billingInvoiceTotals, listedAmount, listedBalance } from './billing-list-amounts';
import { InvoiceEmailHistory } from './invoice-email-history';

type Direction = 'all' | 'receivable' | 'payable';
const UNASSIGNED = 'unassigned';
type FuelPriceInput = { date: string; cdo: number | null; butuan: number | null };

import { allPages } from '../../services/shared/all-pages';

@Component({
  selector: 'app-billing',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [MoneyInput, BillingFuel, Card, DataTable, FilterBar, FormsModule, Icon, ErrorState, InvoiceEmailHistory, Modal],
  templateUrl: './billing.page.html',
})
export class BillingPage {
  private readonly billingApi = inject(BillingService);
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  private readonly payments = inject(PaymentDialog);
  private readonly identity = inject(IdentityService);
  private readonly destroy = inject(DestroyRef);
  private readonly dialog = inject(RecordDialog);
  private readonly directory = invoiceAccounts();
  private readonly spec = invoiceSpec(this.directory);

  private settleId: string | null = this.route.snapshot.queryParamMap.get('settle');
  protected readonly historyCutoff = signal(this.route.snapshot.queryParamMap.get('fuel'));
  protected readonly billingView = signal<'invoices' | 'history' | 'email'>(this.historyCutoff() ? 'history' : 'invoices');
  protected readonly billingViews = [
    { key: 'invoices', label: 'Invoices' }, { key: 'history', label: 'Fuel history' }, { key: 'email', label: 'Email history' },
  ] as const;
  protected readonly companyHistory = signal(!!this.historyCutoff() && !this.route.snapshot.queryParamMap.get('customer_id'));
  protected readonly fuelCustomer = computed(() => this.accounts().find(account => account.id === this.accountId() && account.id !== UNASSIGNED));
  protected readonly fuelHistory = viewChild(BillingFuel);
  protected readonly fuelReviewId = signal<string | null>(null);
  protected readonly fuelUploadOpen = signal(false);
  protected readonly fuelUploadDate = signal('');
  protected readonly fuelFile = signal<File | null>(null);
  protected readonly fuelUploading = signal(false);
  protected readonly fuelUploadError = signal('');
  protected readonly fuelUploadResult = signal<string | null>(null);
  protected readonly fuelManual = signal(false);
  protected readonly fuelRows = signal<FuelPriceInput[]>([]);
  protected readonly validFuelRows = computed(() => this.fuelRows().length > 0 && this.fuelRows().every(
    (row) => row.date && [row.cdo, row.butuan].every((price) => price !== null && price >= 0.01 && price <= 1000),
  ));

  protected readonly awaiting = signal<AwaitingDeliveryTrip[] | null>([]);
  protected readonly list = recordList<Invoice>(this.spec, () => forkJoin({
    invoices: allPages((page) => this.billingApi.list(page)),
    trips: allPages((page) => this.billingApi.awaitingDelivery(page)).pipe(catchError(() => of(null))),
  }).pipe(map(({ invoices, trips }) => {
    // Delivery may finish while the two lists are loading. Prefer the invoice.
    const invoiced = new Set(invoices.filter((row) => row.direction === 'receivable' && row.status !== 'cancelled')
      .map((row) => row.trip_id));
    this.awaiting.set(trips?.filter((trip) => !invoiced.has(trip.id)) ?? null);
    return invoices;
  })));

  protected readonly accounts = computed(() => {
    const invoices = this.list.rows();
    if (!invoices) return [];
    const accounts = new Map<string, { id: string; name: string; count: number; upcoming: number }>();
    for (const { value, label } of this.directory()) {
      accounts.set(value, { id: value, name: label, count: 0, upcoming: 0 });
    }
    for (const invoice of invoices) {
      const id = invoice.customer_id ?? UNASSIGNED;
      const name = id === UNASSIGNED ? 'No customer assigned' : invoice.customer;
      const account = accounts.get(id) ?? { id, name, count: 0, upcoming: 0 };
      account.count++;
      accounts.set(id, account);
    }
    for (const trip of this.awaiting() ?? []) {
      const id = trip.customer_id;
      const account = accounts.get(id) ?? { id, name: trip.customer, count: 0, upcoming: 0 };
      account.upcoming++;
      accounts.set(id, account);
    }
    return [...accounts.values()].sort((a, b) =>
      Number(!a.count && !a.upcoming) - Number(!b.count && !b.upcoming) || a.name.localeCompare(b.name));
  });

  protected readonly accountId = linkedSignal({
    source: this.accounts,
    computation: (accounts, previous): string => {
      const invoices = this.list.rows() ?? [];
      const params = this.route.snapshot.queryParamMap;
      const target = invoices.find((row) => row.id === params.get('settle'));
      const requested = target ? target.customer_id ?? UNASSIGNED : params.get('customer_id');
      const keep = previous?.value || requested;
      if (keep && accounts.some((account) => account.id === keep)) return keep;
      const cutoff = params.get('cutoff');
      const first = (cutoff && invoices.find((row) => row.billing_cutoff?.start === cutoff))
        || invoices.find((row) => row.customer_id);
      return first ? first.customer_id ?? UNASSIGNED : accounts[0]?.id ?? '';
    },
  });

  protected readonly accountInvoices = computed(() =>
    this.list.rows()?.filter((row) => (row.customer_id ?? UNASSIGNED) === this.accountId()) ?? null,
  );

  protected chooseAccount(id: string): void {
    if (!this.accounts().some((account) => account.id === id)) return;
    this.companyHistory.set(false);
    this.fuelReviewId.set(null);
    this.fuelUploadResult.set(null);
    this.accountId.set(id);
    this.direction.set('all');
    this.actionError.set(null);
    void this.router.navigate([], {
      relativeTo: this.route, queryParams: { customer_id: id, cutoff: null }, queryParamsHandling: 'merge', replaceUrl: true,
    });
  }

  protected newInvoice(): void {
    const id = this.accountId();
    this.dialog.create(this.spec, id && id !== UNASSIGNED
      ? { customer_id: id, direction: 'receivable' }
      : id === UNASSIGNED ? { direction: 'payable' } : {});
  }

  protected readonly label = (i: Invoice) => i.number;

  protected readonly openInvoices = computed(() =>
    (this.accountInvoices() ?? []).filter((invoice) => invoice.balance_cents > 0),
  );

  protected recordPayment(): void {
    if (this.openInvoices().length) this.payments.forAny(this.openInvoices());
  }

  protected openCutoffFuelHistory(cutoff: string): void {
    this.companyHistory.set(false);
    this.historyCutoff.set(cutoff);
    this.fuelReviewId.set(null);
    this.fuelUploadResult.set(null);
    this.billingView.set('history');
  }

  protected openFuelUpload(): void {
    const cutoff = this.cutoffs().find((option) => option.value === this.selectedCutoff() && option.schedule);
    this.fuelUploadDate.set(cutoff?.value ?? '');
    this.fuelFile.set(null);
    this.fuelUploadError.set('');
    this.fuelUploadResult.set(null);
    this.fuelManual.set(false);
    this.fuelRows.set([]);
    this.fuelUploadOpen.set(true);
  }

  protected toggleFuelInput(): void {
    this.fuelUploadError.set('');
    this.fuelManual.update((manual) => !manual);
    if (this.fuelManual() && !this.fuelRows().length) this.addFuelRow();
    if (!this.fuelManual()) this.fuelFile.set(null);
  }

  protected addFuelRow(): void {
    this.fuelRows.update((rows) => [...rows, { date: rows.length ? '' : this.fuelUploadDate(), cdo: null, butuan: null }]);
  }

  protected removeFuelRow(index: number): void {
    this.fuelRows.update((rows) => rows.filter((_, position) => position !== index));
  }

  protected updateFuelRow(index: number, fields: Partial<FuelPriceInput>): void {
    this.fuelRows.update((rows) => rows.map((row, position) => position === index ? { ...row, ...fields } : row));
  }

  protected uploadFuelPrices(): void {
    const image = this.fuelFile();
    const cutoff = this.fuelUploadDate();
    const manual = this.fuelManual();
    const customer = this.fuelCustomer();
    if (!customer || !cutoff || this.fuelUploading() || (manual ? !this.validFuelRows() : !image)) return;
    if (!manual && image && image.size > 2 * 1024 * 1024) {
      this.fuelUploadError.set('Choose an image up to 2 MB.');
      return;
    }

    const prices = manual ? this.fuelRows().map((row) => ({
      date: row.date,
      cdo_cents: Math.round(Number(row.cdo) * 100),
      butuan_cents: Math.round(Number(row.butuan) * 100),
    })) : image;
    if (!prices) return;

    this.fuelUploadError.set('');
    this.fuelUploading.set(true);
    this.billingApi.uploadFuelPricing(prices, cutoff, customer.id).pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: (review) => {
        this.fuelUploading.set(false);
        this.fuelUploadOpen.set(false);
        this.companyHistory.set(false);
        this.historyCutoff.set(review.cutoff_start);
        this.fuelReviewId.set(review.id);
        if (review.status === 'approved') {
          const count = review.changes_count ?? 0;
          this.fuelUploadResult.set(count === 0
            ? 'Fuel prices applied. No invoice amounts changed.'
            : `Fuel prices applied. Updated ${count} ${count === 1 ? 'invoice' : 'invoices'}.`);
          this.list.refresh();
        }
        this.billingView.set('history');
      },
      error: (error) => {
        this.fuelUploading.set(false);
        this.fuelUploadError.set(error.error?.errors?.image?.[0] ?? error.error?.message ?? 'Could not upload the fuel prices.');
      },
    });
  }

  constructor() {
    this.dialog.savedFor(this.spec).pipe(takeUntilDestroyed()).subscribe((invoice) => {
      this.chooseAccount(invoice.customer_id ?? UNASSIGNED);
      this.selectedCutoff.set(invoice.billing_cutoff?.start ?? 'none');
    });
    this.payments.recorded.pipe(takeUntilDestroyed()).subscribe(() => {
      this.selectedIds.set(new Set());
      this.list.refresh();
    });

    effect(() => {
      const rows = this.list.rows();

      if (this.settleId === null || rows === null) return;

      const invoice = rows.find((row) => row.id === this.settleId);

      this.settleId = null;
      void this.router.navigate([], { relativeTo: this.route, queryParams: { customer_id: this.accountId() }, replaceUrl: true });

      if (invoice && invoice.balance_cents > 0) this.payments.forInvoice(invoice);
    });
  }

  protected openDocument(invoice: Invoice): void {
    this.router.navigate(['/billing', invoice.id], {
      queryParams: { customer_id: this.accountId(), cutoff: this.selectedCutoff() },
    });
  }

  protected exportList(): void {
    if (!this.accountId()) return;
    const direction = this.direction();

    window.location.assign(
      this.billingApi.exportUrl({
        customer_id: this.accountId(),
        direction: direction === 'all' ? undefined : direction,
        cutoff: this.selectedCutoff() === 'all' ? undefined : this.selectedCutoff(),
      }),
    );
  }

  protected readonly direction = signal<Direction>('all');

  protected readonly filters = computed<FilterOption[]>(() => {
    const rows = this.accountInvoices() ?? [];
    return [
      { value: 'all', label: 'All', count: rows.length },
      {
        value: 'receivable',
        label: 'Receivables',
        count: rows.filter((r) => r.direction === 'receivable').length,
      },
      {
        value: 'payable',
        label: 'Payables',
        count: rows.filter((r) => r.direction === 'payable').length,
      },
    ];
  });

  private readonly directionRows = computed(() => {
    const rows = this.accountInvoices();
    if (rows === null) return null;
    const d = this.direction();
    return d === 'all' ? rows : rows.filter((r) => r.direction === d);
  });

  private cutoffHint(period: BillingCutoff): string {
    if (Date.parse(period.end) - Date.parse(period.start) === 6 * 86_400_000) return 'Wednesday through Tuesday';
    if (period.end.endsWith('-12-31')) return 'Year-end cutoff';
    if (period.start.endsWith('-01-01')) return 'First cutoff of the year';
    return `${Number(period.start.slice(-2))}th–${Number(period.end.slice(-2))}th trip cutoff`;
  }

  protected readonly cutoffs = computed(() => {
    const periods = new Map<string, BillingCutoff>();
    let hasOtherInvoices = false;
    for (const invoice of this.directionRows() ?? []) {
      const period = invoice.billing_cutoff;
      if (period) periods.set(period.start, period);
      else hasOtherInvoices = true;
    }

    const options = [...periods.values()]
      .sort((a, b) => b.start.localeCompare(a.start))
      .map((period) => ({
        value: period.start,
        label: cutoffRange(period.start, period.end),
        hint: this.cutoffHint(period),
        schedule: {
          billing: cutoffRange(period.billing_from, period.billing_to),
          payment: cutoffDate(period.payment_target),
        },
      }));
    if (hasOtherInvoices) {
      return [...options, { value: 'none', label: 'No trip cutoff', hint: '', schedule: null }];
    }
    return options;
  });

  protected readonly selectedCutoff = linkedSignal({
    source: this.cutoffs,
    computation: (options, previous): string => {
      const selected = previous?.value;
      if (selected && (selected === 'all' || options.some((option) => option.value === selected))) {
        return selected;
      }
      if (!previous?.source.length) {
        const requested = this.route.snapshot.queryParamMap.get('cutoff');
        if (requested && (requested === 'all' || options.some((option) => option.value === requested))) return requested;
      }
      return options[0]?.value ?? '';
    },
  });

  protected readonly cutoffNavigation = computed(() => {
    const options = this.cutoffs();
    const selected = this.selectedCutoff();
    const current = options.find((period) => period.value === selected);
    const periods = options.filter((period) => period.schedule !== null);
    const index = periods.findIndex((period) => period.value === selected);

    return {
      label: current?.label ?? 'All cutoffs',
      hint: current?.hint || 'Trip cutoff',
      schedule: current?.schedule ?? null,
      previous: index >= 0 ? periods[index + 1]?.value : undefined,
      next: index > 0 ? periods[index - 1]?.value : undefined,
    };
  });

  protected browseCutoff(period: string | undefined): void {
    if (period === undefined) return;
    this.selectedCutoff.set(period);
    this.actionError.set(null);
  }

  protected readonly rows = computed(() => {
    const rows = this.directionRows();
    if (rows === null) return null;

    const selected = this.selectedCutoff();
    if (selected && selected !== 'all') {
      return rows.filter((invoice) => (invoice.billing_cutoff?.start ?? 'none') === selected);
    }

    return [...rows].sort((a, b) =>
      (b.billing_cutoff?.start ?? '').localeCompare(a.billing_cutoff?.start ?? ''),
    );
  });

  protected readonly groupedInvoices = computed(() => billingInvoiceTotals(this.rows() ?? []));

  protected readonly canManage = computed(() => this.identity.can('billing.manage'));
  protected readonly updating = signal(false);
  protected readonly reprinting = signal(false);
  protected readonly actionError = signal<string | null>(null);
  private readonly selectedIds = linkedSignal(() => {
    this.accountId();
    this.direction();
    this.selectedCutoff();
    return new Set<string>();
  });

  private readonly selectedRows = computed(() =>
    (this.rows() ?? []).filter((invoice) => this.selectedIds().has(invoice.id)),
  );
  protected readonly pendingSelection = computed(() =>
    this.selectedRows().filter((invoice) => invoice.billing_status === 'pending'),
  );
  protected readonly billedSelection = computed(() =>
    this.selectedRows().filter((invoice) => invoice.billing_status === 'billed'),
  );
  protected readonly rowSelection = (invoice: Invoice): boolean => this.selectedIds().has(invoice.id);
  protected readonly reprintGroups = computed(() => {
    const selected = this.selectedRows();
    const target = this.selectedCutoff();
    const invoices = selected.length ? selected : (target && target !== 'all' ? this.rows() ?? [] : []);
    const groups = new Map<InvoiceReprintFormat, string[]>();
    for (const invoice of invoices) {
      const format = invoiceReprintFormat(invoice);
      const ids = groups.get(format);
      if (ids) ids.push(invoice.id);
      else groups.set(format, [invoice.id]);
    }

    return [...groups].map(([format, ids]) => ({
      format, ids,
      label: groups.size === 1 && selected.length ? 'selected'
        : groups.size === 1 && target === 'none' ? 'listed invoices'
        : format === 'billing-sheet' ? 'billing sheets' : 'invoice PDFs',
    }));
  });

  protected readonly revertTarget = computed(() => {
    if (!this.canManage() || !this.cutoffNavigation().schedule) return null;
    const invoices = (this.rows() ?? []).filter(row => row.billing_status === 'billed');
    if (!invoices.length) return null;
    return {
      cutoff: this.selectedCutoff(), customerId: this.accountId(), ids: invoices.map(row => row.id),
      customer: invoices[0].customer, period: this.cutoffNavigation().label,
    };
  });
  protected readonly revertPrompt = signal<ReturnType<typeof this.revertTarget>>(null);

  protected openRevertPrompt(): void {
    this.actionError.set(null);
    this.revertPrompt.set(this.revertTarget());
  }

  protected revertCutoff(): void {
    const target = this.revertPrompt();
    if (!target || this.updating() || !this.canManage()) return;
    this.updating.set(true);
    this.actionError.set(null);
    this.billingApi.revertCutoff(target.cutoff, target.customerId, target.ids).subscribe({
      next: () => {
        this.revertPrompt.set(null);
        this.selectedIds.set(new Set());
        this.updating.set(false);
        this.list.refresh();
      },
      error: failure => {
        this.updating.set(false);
        this.actionError.set(failure.error?.message ?? 'Could not revert billing for this cutoff.');
      },
    });
  }

  protected downloadCutoff(): void {
    if (!this.accountId() || !this.cutoffNavigation().schedule || this.reprinting() || this.updating()) return;

    const cutoff = this.selectedCutoff();
    this.reprinting.set(true);
    this.actionError.set(null);
    this.billingApi.downloadCutoff(cutoff, this.accountId()).pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: (response) => {
        saveDownload(response, `billing-cutoff-${cutoff}.pdf`);
        this.reprinting.set(false);
      },
      error: ({ status }) => {
        this.reprinting.set(false);
        this.actionError.set(status === 404
          ? 'There are no active trip invoices for this cutoff.'
          : 'Could not prepare the billing cutoff PDF. Refresh billing and try again.');
      },
    });
  }

  protected reprint(ids: string[], format: InvoiceReprintFormat, mode: FileDelivery): void {
    if (!ids.length || this.reprinting() || this.updating()) return;
    this.reprinting.set(true);
    this.actionError.set(null);
    this.billingApi.reprint(ids, format).pipe(takeUntilDestroyed(this.destroy)).subscribe({
      next: (response) => {
        if (mode === 'print' && response.body) printFile(response.body);
        else saveDownload(response, format === 'billing-sheet' ? 'billing-invoices.pdf' : 'invoices.pdf');
        this.reprinting.set(false);
      },
      error: () => {
        this.reprinting.set(false);
        this.actionError.set('Could not prepare the selected invoices. Refresh billing and try again.');
      },
    });
  }

  protected selectRows(invoices: Invoice[], checked: boolean): void {
    const ids = new Set(this.selectedIds());
    for (const invoice of invoices) {
      if (checked) ids.add(invoice.id);
      else ids.delete(invoice.id);
    }
    this.selectedIds.set(ids);
    this.actionError.set(null);
  }

  protected readonly billingSheets = signal<{ key: string; label: string; ids: string[] }[]>([]);
  protected readonly invoiceNumbers = signal<Record<string, string>>({});
  protected readonly validInvoiceNumbers = computed(() => {
    const numbers = this.billingSheets().map(sheet => this.invoiceNumbers()[sheet.key] ?? '');
    return numbers.length > 0 && numbers.every(number => /^[0-9]{1,9}$/.test(number))
      && new Set(numbers.map(Number)).size === numbers.length;
  });

  protected openBillingPrompt(): void {
    const groups = new Map<string, { key: string; label: string; ids: string[] }>();
    for (const invoice of this.pendingSelection()) {
      const period = invoice.billing_cutoff;
      const key = invoice.customer_id && period
        ? [invoice.customer_id, period.start, invoice.currency].join('|') : invoice.id;
      const label = [invoice.customer, period ? cutoffRange(period.start, period.end) : invoice.number, invoice.currency].join(' · ');
      const group = groups.get(key) ?? { key, label, ids: [] };
      group.ids.push(invoice.id);
      groups.set(key, group);
    }
    this.actionError.set(null);
    this.invoiceNumbers.set({});
    this.billingSheets.set([...groups.values()]);
  }

  protected setInvoiceNumber(key: string, number: string): void {
    this.invoiceNumbers.update(numbers => ({ ...numbers, [key]: number }));
  }

  protected markBilled(): void {
    if (!this.validInvoiceNumbers() || this.updating() || !this.canManage()) return;
    const numbers: Record<string, string> = {};
    for (const sheet of this.billingSheets()) {
      for (const id of sheet.ids) numbers[id] = this.invoiceNumbers()[sheet.key];
    }
    const ids = Object.keys(numbers);

    this.updating.set(true);
    this.actionError.set(null);
    this.billingApi.markBilledAndDownload(ids, numbers).subscribe({
      next: (sheet) => {
        this.billingSheets.set([]);
        saveDownload(sheet, 'billing-invoice.pdf');
        const changed = new Set(ids);
        this.selectedIds.update(
          (selected) => new Set([...selected].filter((id) => !changed.has(id))),
        );
        this.list.refresh();
        this.updating.set(false);
      },
      error: (failure: { error?: unknown }) => void this.showBillingError(failure.error),
    });
  }

  private async showBillingError(error: unknown): Promise<void> {
    let message = 'Could not mark those trips as billed and generate the billing sheet.';
    if (error instanceof Blob && error.type.includes('json')) {
      try {
        const body = JSON.parse(await error.text());
        if (typeof body?.message === 'string') message = body.message;
      } catch {
        // Keep the default message if the response does not contain readable JSON.
      }
    }
    this.actionError.set(message);
    this.updating.set(false);
  }

  protected markPaid(): void {
    const ids = this.billedSelection().map((invoice) => invoice.id);
    if (ids.length > 0 && !this.updating() && this.canManage()) this.payments.forSettlement(ids);
  }

  private sumBalance(pred: (i: Invoice) => boolean): number {
    return (this.accountInvoices() ?? []).filter(pred).reduce((t, i) => t + i.balance_cents, 0);
  }

  private sumPaid(pred: (i: Invoice) => boolean): number {
    return (this.accountInvoices() ?? []).filter(pred).reduce((t, i) => t + i.paid_cents, 0);
  }

  private readonly unsettled = (i: Invoice): boolean => i.status !== 'paid';

  protected readonly receivable = computed(() =>
    this.sumBalance((i) => i.direction === 'receivable' && this.unsettled(i)),
  );

  protected readonly payable = computed(() =>
    this.sumBalance((i) => i.direction === 'payable' && this.unsettled(i)),
  );

  protected readonly collected = computed(() => this.sumPaid((i) => i.direction === 'receivable'));

  protected readonly overdue = computed(() => this.sumBalance((i) => i.status === 'overdue'));

  protected readonly fmt = fmt;

  private readonly cutoffColumns: Column<Invoice>[] = [
    {
      label: 'Trip cutoff',
      value: (i) =>
        i.billing_cutoff ? cutoffRange(i.billing_cutoff.start, i.billing_cutoff.end) : null,
    },
    {
      label: 'Billing window',
      value: (i) =>
        i.billing_cutoff
          ? cutoffRange(i.billing_cutoff.billing_from, i.billing_cutoff.billing_to)
          : null,
    },
    {
      label: 'Recommended payment date',
      value: (i) => (i.billing_cutoff ? cutoffDate(i.billing_cutoff.payment_target) : null),
    },
  ];

  protected readonly columns = computed<Column<Invoice>[]>(() => [
    { label: 'Number', kind: 'strong', value: (i) => i.billing_number ?? i.number, sub: (i) => i.billing_number ? i.number : null },
    {
      label: 'Party',
      value: (i) => i.customer,
      sub: (i) => (i.direction === 'receivable' ? 'Receivable' : 'Payable'),
    },
    { label: 'Trip', kind: 'muted', value: (i) => i.trip_reference, sub: (i) => i.trip_fuel_paid_by_owner ? 'KFuel paid by owner' : null },
    ...(this.directionRows()?.some((i) => i.dispatch_slip_number !== undefined)
      ? [{ label: 'Dispatch slip number', value: (i: Invoice) => i.dispatch_slip_number ?? null }] : []),
    ...(this.directionRows()?.some((i) => i.drop_count !== undefined)
      ? [{
          label: 'Number of drops', kind: 'num' as const,
          value: (i: Invoice) => i.drop_count == null ? null : String(i.drop_count),
          sub: (i: Invoice) => i.drop_fee_cents ? `${fmt.money(i.drop_fee_cents, i.currency)} extra` : null,
        }] : []),
    ...(this.directionRows()?.some((i) => i.stripping_box_count != null)
      ? [{
          label: 'Stripping', kind: 'num' as const,
          value: (i: Invoice) => i.stripping_fee_cents ? fmt.pesos(i.stripping_fee_cents, i.currency) : null,
          sub: (i: Invoice) => i.stripping_box_count && i.stripping_rate_cents
            ? `${i.stripping_box_count} ${i.stripping_box_count === 1 ? 'box' : 'boxes'} × ${fmt.pesos(i.stripping_rate_cents, i.currency)}` : null,
        }] : []),
    { label: 'Zone', value: (i) => i.trip_zone?.code ?? null, sub: (i) => i.trip_zone?.name ?? null },
    ...(this.selectedCutoff() === 'all' ? this.cutoffColumns : []),
    { label: 'Issued', kind: 'num', value: (i) => fmt.date(i.issued_at), date: (i) => i.issued_at },
    { label: 'Due', kind: 'num', value: (i) => fmt.date(i.due_at) },
    {
      label: 'Trip rate / amount',
      kind: 'num',
      value: (i) => fmt.money(listedAmount(i), i.currency),
      sub: (i) => i.trip_diesel_price_cents == null ? null : `${fmt.pesos(i.trip_diesel_price_cents)}/L diesel`,
    },
    {
      label: 'Balance',
      kind: 'num',
      value: (i) => fmt.money(listedBalance(i), i.currency),
      sub: (i) => i.paid_cents > 0 ? `paid ${fmt.money(i.paid_cents, i.currency)}` : null,
    },
    {
      label: 'Status',
      kind: 'status',
      status: (i) => i.billing_status ?? i.status,
      sub: (i) =>
        i.billing_status && (i.status === 'partial' || i.status === 'overdue')
          ? statusLabel(i.status)
          : null,
    },
  ]);
}
