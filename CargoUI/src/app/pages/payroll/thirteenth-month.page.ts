import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { Subject, catchError, map, of, switchMap } from 'rxjs';
import { accountLabels, CashFlowSource } from '../../models/finance/cash-flow-source.model';
import { IdentityService } from '../../services/identity/identity.service';
import { ApiService } from '../../services/shared/api.service';
import { CashFlowSourceField } from '../../shared/cash-flow-source-field';
import { fmt } from '../../shared/format';
import { Icon } from '../../shared/icon';
import { Modal } from '../../shared/modal';
import { MoneyInput } from '../../shared/money-input';
import { ErrorState, SkeletonRows } from '../../shared/states';
import { TablePager } from '../../shared/table-pager';

interface Basis {
  basic_cents: number;
  adjustment_cents: number;
  outside_cents: number;
  note: string | null;
}

interface EmployeeRow extends Basis {
  id: string;
  name: string;
  employee_no: string;
  position: string;
  hired_on: string | null;
  active: boolean;
  draft_cents: number;
  earned_cents: number;
  paid_cents: number;
  balance_cents: number;
  reviewed: boolean;
  version: string | null;
  periods: {
    reference: string; scope: string; start: string; end: string; draft: boolean;
    basic_cents: number; full_cents: number; split: 'trips' | 'review' | null;
  }[];
  history: (Basis & {
    id: string; at: string; author: string; gross_cents: number; withheld_cents: number;
    funding_source: CashFlowSource | null; budget_subcategory: string | null;
  })[];
}

const path = 'payroll/thirteenth-month/';
const cents = (value: number | null) => Math.round((value ?? 0) * 100);
const valid = (value: number | null) => value !== null && Number.isFinite(value) && Math.abs(value - cents(value) / 100) < 1e-8;

@Component({
  selector: 'app-thirteenth-month',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [FormsModule, CashFlowSourceField, Icon, Modal, MoneyInput, ErrorState, SkeletonRows, TablePager],
  templateUrl: './thirteenth-month.page.html',
  styleUrl: './thirteenth-month.page.css',
})
export class ThirteenthMonthPage {
  private readonly api = inject(ApiService);
  protected readonly identity = inject(IdentityService);
  protected readonly fmt = fmt;
  protected readonly labels = accountLabels;
  protected readonly currentYear = Number(new Intl.DateTimeFormat('en', { year: 'numeric', timeZone: 'Asia/Manila' }).format(new Date()));
  protected readonly year = signal(this.currentYear);
  protected readonly rows = signal<EmployeeRow[]>([]);
  protected readonly loading = signal(true);
  protected readonly failed = signal(false);
  private readonly requests = new Subject<number>();
  protected readonly search = signal('');
  protected readonly status = signal('');
  protected readonly page = signal(0);
  protected readonly size = signal(10);
  protected readonly states = ['Needs review', 'Ready', 'Paid', 'Overpaid', 'Draft only', 'No earnings'];
  protected readonly selected = signal<EmployeeRow | null>(null);
  protected readonly paying = signal(false);
  protected readonly busy = signal(false);
  protected readonly notice = signal('');
  protected readonly error = signal('');
  protected readonly adjustment = signal<number | null>(0);
  protected readonly outside = signal<number | null>(0);
  protected readonly withheld = signal<number | null>(0);
  protected readonly note = signal('');
  protected readonly eligible = signal(false);
  protected readonly source = signal<CashFlowSource | ''>('');
  protected readonly subcategory = signal('');

  constructor() {
    this.requests.pipe(
      switchMap(year => this.api.get<{ employees: EmployeeRow[] }>(path + year).pipe(
        map(result => result.employees), catchError(() => of(null)),
      )), takeUntilDestroyed(),
    ).subscribe(rows => {
      this.rows.set(rows ?? []);
      this.failed.set(!rows);
      this.loading.set(false);
    });
    this.load(this.currentYear);
  }

  protected load(year: number): void {
    if (year < 1900 || year > this.currentYear) return;
    this.year.set(year);
    this.loading.set(true);
    this.failed.set(false);
    this.notice.set('');
    this.page.set(0);
    this.requests.next(year);
  }

  protected state(row: EmployeeRow): string {
    if (row.balance_cents < 0) return 'Overpaid';
    if (row.balance_cents > 0) return row.reviewed ? 'Ready' : 'Needs review';
    if (row.paid_cents) return row.reviewed ? 'Paid' : 'Needs review';
    if (row.periods.some(p => !p.draft && p.split === 'review') && !row.reviewed) return 'Needs review';
    return row.draft_cents ? 'Draft only' : 'No earnings';
  }

  protected readonly totals = computed(() => this.rows().reduce((sum, row) => ({
    earned: sum.earned + row.earned_cents,
    paid: sum.paid + row.paid_cents,
    due: sum.due + Math.max(0, row.balance_cents),
    ready: sum.ready + (row.reviewed ? Math.max(0, row.balance_cents) : 0),
    draft: sum.draft + row.draft_cents,
  }), { earned: 0, paid: 0, due: 0, ready: 0, draft: 0 }));

  protected readonly filtered = computed(() => {
    const q = this.search().trim().toLowerCase();
    return this.rows().filter(r => (!this.status() || this.state(r) === this.status())
      && [r.name, r.employee_no, r.position].join(' ').toLowerCase().includes(q));
  });
  protected readonly index = computed(() => Math.min(this.page(), Math.max(0, Math.ceil(this.filtered().length / this.size()) - 1)));
  protected readonly visible = computed(() => this.filtered().slice(this.index() * this.size(), (this.index() + 1) * this.size()));

  protected draftEstimate(draft: number, basic: number): number {
    return Math.ceil((basic + draft) / 12) - Math.ceil(basic / 12);
  }

  protected open(row: EmployeeRow): void {
    this.selected.set(row);
    this.adjustment.set(row.adjustment_cents / 100);
    this.outside.set(row.outside_cents / 100);
    this.note.set(row.note ?? '');
    this.eligible.set(false);
    this.withheld.set(null);
    this.source.set('');
    this.subcategory.set('');
    this.paying.set(false);
    this.error.set('');
    this.notice.set('');
  }

  protected readonly preview = computed(() => {
    const row = this.selected()!;
    const basic = row.basic_cents + cents(this.adjustment());
    const earned = Math.ceil(Math.max(0, basic) / 12);
    const balance = earned - row.paid_cents + row.outside_cents - cents(this.outside());
    const crossYear = row.periods.some(p => p.split === 'review' && !p.draft);
    const needsNote = !!(this.adjustment() || this.outside() || crossYear);
    const changed = !valid(this.adjustment()) || !valid(this.outside())
      || cents(this.adjustment()) !== row.adjustment_cents || cents(this.outside()) !== row.outside_cents
      || this.note().trim() !== (row.note ?? '');
    const canReview = valid(this.adjustment()) && valid(this.outside()) && cents(this.outside()) >= 0
      && basic >= 0 && (basic > 0 || !!row.version) && (!needsNote || !!this.note().trim()) && this.eligible();
    const net = row.balance_cents - cents(this.withheld());
    const canPay = row.reviewed && !changed && row.balance_cents > 0 && valid(this.withheld())
      && cents(this.withheld()) >= 0 && net > 0 && !!this.source() && !!this.subcategory();
    return { basic, earned, balance, net, crossYear, needsNote, changed, canReview, canPay };
  });

  protected submit(): void {
    const row = this.selected();
    const pay = this.paying();
    if (!row || this.busy() || !(pay ? this.preview().canPay : this.preview().canReview)) return;
    const body = pay ? {
      action: 'pay', gross_cents: row.balance_cents, withheld_cents: cents(this.withheld()),
      funding_source: this.source(), budget_subcategory: this.subcategory(),
    } : {
      action: 'review', adjustment_cents: cents(this.adjustment()), outside_cents: cents(this.outside()),
      eligible: this.eligible(), note: this.note().trim(),
    };
    this.busy.set(true);
    this.error.set('');
    this.api.post<EmployeeRow>(path + this.year() + '/' + row.id, {
      ...body, version: row.version, basic_cents: row.basic_cents,
    }).subscribe({
      next: result => {
        this.busy.set(false);
        this.rows.update(rows => rows.map(r => r.id === result.id ? result : r));
        if (!pay && result.balance_cents > 0) {
          this.open(result);
          this.paying.set(true);
        } else {
          this.selected.set(null);
          this.notice.set(row.name + (pay ? ' • Payment recorded.' : ' • Review saved.'));
        }
      },
      error: failure => {
        this.busy.set(false);
        this.error.set(failure.error?.message ?? 'Could not confirm the result. Refresh before trying again.');
      },
    });
  }
}
