import { ChangeDetectionStrategy, Component, computed, DestroyRef, inject, linkedSignal, signal } from '@angular/core';
import { HttpErrorResponse } from '@angular/common/http';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { map, merge, tap } from 'rxjs';

import { Confirm } from '../../shared/confirm';
import { Employee, ModuleState, RosterOverview, StaffCredentials, UnlinkedEmployeeLogin } from '../../models/hr/hr.model';
import { employeeSpec } from '../../services/hr/employee.form';
import { EmployeeService } from '../../services/hr/employee.service';
import { AccessService } from '../../services/identity/access.service';
import { IdentityService } from '../../services/identity/identity.service';
import { allPages } from '../../services/shared/all-pages';
import { Card } from '../../shared/card';
import { EmployeePayComponents } from './employee-pay-components';
import { EmployeeStoreCredits } from './employee-store-credits';
import { Field } from '../../shared/field';
import { fmt } from '../../shared/format';
import { Icon } from '../../shared/icon';
import { ListToolbar } from '../../shared/list-toolbar';
import { Modal } from '../../shared/modal';
import { RecordDialog } from '../../shared/record-dialog';
import { recordList } from '../../shared/record-list';
import { ErrorState, SkeletonRows } from '../../shared/states';
import { StatusPill } from '../../shared/status-pill';
import { TablePager } from '../../shared/table-pager';

@Component({
  selector: 'app-employees',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [
    Card,
    EmployeePayComponents,
    EmployeeStoreCredits,
    Field,
    Icon,
    ListToolbar,
    Modal,
    ErrorState,
    SkeletonRows,
    StatusPill,
    TablePager,
    ReactiveFormsModule,
    RouterLink,
  ],
  templateUrl: './employees.page.html',
})
export class EmployeesPage {
  protected readonly identity = inject(IdentityService);
  private readonly employeesApi = inject(EmployeeService);
  private readonly accessApi = inject(AccessService);
  private readonly fb = inject(FormBuilder);
  private readonly route = inject(ActivatedRoute);
  private readonly destroyRef = inject(DestroyRef);
  private readonly dialog = inject(RecordDialog);

  protected readonly fmt = fmt;
  protected readonly passwordStatus: Record<NonNullable<Employee['password_setup']>, string> = {
    unissued: 'First password not yet issued',
    pending: 'Awaiting password change',
    expired: 'Temporary password expired',
  };

  protected readonly inputClass =
    'h-10 w-full rounded-control border border-cr-line bg-cr-surface px-3 text-[14px] text-cr-ink placeholder:text-cr-ink-muted focus:border-cr-blue focus:outline-none';

  private readonly spec = employeeSpec();

  protected readonly profileId = this.route.snapshot.paramMap.get('employeeId');
  protected readonly list = recordList<Employee>(this.spec, () => {
    const id = this.profileId;
    return id === null
      ? allPages((page) => this.employeesApi.list(page))
      : this.employeesApi.get(encodeURIComponent(id)).pipe(map((employee) => [employee]));
  });

  protected readonly rows = this.list.rows;

  protected readonly overview = signal<RosterOverview | null>(null);
  protected readonly unlinkedLogins = signal<UnlinkedEmployeeLogin[]>([]);
  protected readonly unlinkedLoginsError = signal(false);
  protected readonly employeeSetupError = signal('');
  protected readonly search = signal('');
  private readonly searchTerms = computed(() => this.search().toLowerCase().trim().split(/\s+/).filter(Boolean));

  protected readonly matchingEmployees = computed(() => {
    const rows = this.rows();
    if (rows === null || this.searchTerms().length === 0) return rows;

    return rows.filter((employee) => this.matchesSearch([
      employee.full_name, employee.employee_no, employee.email, employee.account_email,
      employee.position, employee.department, employee.role_label, employee.status,
      employee.contact, employee.licence_no, ...(employee.additional_positions?.map((job) => job.name) ?? []),
    ]));
  });

  protected readonly matchingLogins = computed(() =>
    this.unlinkedLogins().filter((login) => this.matchesSearch([login.name, login.email, login.role_label])),
  );

  protected readonly employeePageSize = signal(10);
  protected readonly loginPageSize = signal(10);
  protected readonly employeeCount = computed(() => this.matchingEmployees()?.length ?? 0);
  protected readonly loginCount = computed(() => this.matchingLogins().length);
  protected readonly employeePage = this.tablePage(this.employeeCount, this.employeePageSize);
  protected readonly loginPage = this.tablePage(this.loginCount, this.loginPageSize);
  protected readonly visibleEmployees = computed(() => {
    const start = this.employeePage() * this.employeePageSize();
    return this.matchingEmployees()?.slice(start, start + this.employeePageSize()) ?? null;
  });
  protected readonly visibleLogins = computed(() => {
    const start = this.loginPage() * this.loginPageSize();
    return this.matchingLogins().slice(start, start + this.loginPageSize());
  });

  private tablePage(count: () => number, size: () => number) {
    return linkedSignal<{ search: string; count: number; size: number }, number>({
      source: () => ({ search: this.search(), count: count(), size: size() }),
      computation: (current, previous) => {
        if (!previous || current.search !== previous.source.search || current.size !== previous.source.size) return 0;
        return Math.min(previous.value, Math.max(0, Math.ceil(current.count / current.size) - 1));
      },
    });
  }
  private readonly confirm = inject(Confirm);
  protected readonly accessOpen = signal(false);
  protected readonly subject = signal<Employee | null>(null);

  protected readonly moduleState = signal<ModuleState | null>(null);
  protected readonly credentials = signal<StaffCredentials | null>(null);
  protected readonly accessError = signal<string | null>(null);
  protected readonly accessNotice = signal<string | null>(null);
  protected readonly busy = signal(false);

  protected readonly picked = signal<Set<string>>(new Set());

  protected readonly accountForm = this.fb.group({
    email: ['', [Validators.required, Validators.email]],
    role: ['dispatcher', Validators.required],
  });

  protected readonly roles = signal<{ value: string; label: string }[]>([]);

  constructor() {
    if (this.profileId === null) {
      this.refreshOverview();
      const saved = this.dialog.savedFor(this.spec).pipe(tap((employee) => {
        const credentials = this.employeesApi.takeCredentials(employee);
        if (credentials) {
          this.openAccess(employee);
          this.credentials.set(credentials);
          return;
        }
        const setupEmail = this.dialog.defaults()['email'];
        if (setupEmail && setupEmail === this.identity.me()?.email) this.openAccess(employee);
      }));
      merge(saved, this.dialog.deletedFor(this.spec))
        .pipe(takeUntilDestroyed())
        .subscribe(() => this.refreshOverview());
    }

    this.accessApi.roles(true).subscribe({
      next: (res) =>
        this.roles.set(
          res.data
            .filter((role) => role.key !== 'customer')
            .map((role) => ({ value: role.key, label: role.name })),
        ),
      error: () => this.roles.set([]),
    });
  }

  private refreshOverview(): void {
    this.employeesApi.overview().subscribe({
      next: (overview) => this.overview.set(overview),
      error: () => this.overview.set(null),
    });
    if (this.profileId === null) this.refreshUnlinkedLogins();
  }

  protected refreshUnlinkedLogins(): void {
    allPages((page) => this.employeesApi.unlinkedLogins(page))
      .pipe(takeUntilDestroyed(this.destroyRef))
      .subscribe({
        next: (logins) => {
          this.unlinkedLogins.set(logins);
          this.unlinkedLoginsError.set(false);
        },
        error: () => this.unlinkedLoginsError.set(true),
      });
  }

  protected setupMyEmployeeRecord(): void {
    const me = this.identity.me();
    const rows = this.rows();
    if (me?.role !== 'administrator' || !this.identity.can('hr.manage') || rows === null) return;

    this.employeeSetupError.set('');
    const email = me.email.trim().toLowerCase();
    const matches = rows.filter((employee) => employee.email?.trim().toLowerCase() === email);
    if (matches.length > 1 || matches[0]?.has_account) {
      this.employeeSetupError.set(matches.length > 1
        ? 'More than one employee record has your email. Open your own record from the roster to link it.'
        : 'An employee record with your email already has a login. Check that record before linking your administrator account.');
      return;
    }

    if (matches.length === 1) {
      this.openAccess(matches[0]);
      return;
    }

    const names = me.name.trim().split(/\s+/);
    const lastName = names.length > 1 ? names.pop() : '';
    this.dialog.create(this.spec, {
      first_name: names.join(' '),
      last_name: lastName,
      email: me.email,
    });
  }

  protected readonly payFor = signal<Employee | null>(null);
  protected readonly payOpen = signal(false);
  protected readonly tabFor = signal<Employee | null>(null);
  protected readonly tabOpen = signal(false);

  protected openPay(employee: Employee): void {
    this.payFor.set(employee);
    this.payOpen.set(true);
  }

  protected openTab(employee: Employee): void {
    this.tabFor.set(employee);
    this.tabOpen.set(true);
  }

  protected openAccess(employee: Employee): void {
    this.subject.set(employee);
    this.accessOpen.set(true);
    this.credentials.set(null);
    this.accessError.set(null);
    this.accessNotice.set(null);
    this.moduleState.set(null);

    this.accountForm.reset({
      email: employee.email ?? '',
      role: employee.role ?? this.roles()[0]?.value ?? '',
    });

    if (employee.has_account) this.loadModules(employee);
  }

  private loadModules(employee: Employee): void {
    this.employeesApi.modules(employee.id).subscribe({
      next: (state) => {
        this.moduleState.set(state);
        this.picked.set(
          new Set(state.customised ? state.assigned : state.available.map((m) => m.key)),
        );
      },
      error: () => this.accessError.set('Could not read what this account can see.'),
    });
  }

  protected createAccount(): void {
    const employee = this.subject();

    if (!employee || this.accountForm.invalid) {
      this.accountForm.markAllAsTouched();

      return;
    }

    this.busy.set(true);
    this.accessError.set(null);

    const { email, role } = this.accountForm.getRawValue();

    this.employeesApi
      .createAccount(employee.id, {
        email: String(email),
        role: String(role),
      })
      .subscribe({
        next: (result) => {
          this.busy.set(false);
          this.credentials.set(result.credentials);
          this.subject.set(result.employee);
          this.list.refresh();
          this.refreshOverview();
          this.loadModules(result.employee);
        },
        error: (error: HttpErrorResponse) => {
          this.busy.set(false);
          this.accessError.set(this.messageFor(error));
        },
      });
  }

  protected linkAdministrator(): void {
    const employee = this.subject();
    if (!employee || employee.has_account || this.busy()) return;

    this.busy.set(true);
    this.accessError.set(null);

    this.employeesApi.linkAdministrator(employee.id).subscribe({
      next: (updated) => {
        this.busy.set(false);
        this.subject.set(updated);
        this.accessNotice.set('Your administrator login is linked. Reopen the mobile app to refresh your payroll and eMart access.');
        this.list.refresh();
        this.refreshOverview();
        this.loadModules(updated);
      },
      error: (error: HttpErrorResponse) => {
        this.busy.set(false);
        this.accessError.set(this.messageFor(error));
      },
    });
  }

  protected changeRole(): void {
    const employee = this.subject();
    const role = this.accountForm.getRawValue().role;

    if (!employee || !role) return;

    this.busy.set(true);
    this.accessError.set(null);

    this.employeesApi.assignRole(employee.id, String(role)).subscribe({
      next: (updated) => {
        this.busy.set(false);
        this.subject.set(updated);
        this.accessNotice.set(
          'Role updated. Any custom module selection was cleared, so this account sees everything the new role allows.',
        );
        this.loadModules(updated);
        this.list.refresh();
      },
      error: (error: HttpErrorResponse) => {
        this.busy.set(false);
        this.accessError.set(this.messageFor(error));
      },
    });
  }

  protected async issuePassword(reset = false): Promise<void> {
    const employee = this.subject();
    if (!employee || this.busy() || !(reset ? employee.can_reset_password : employee.can_enable_driver_login)) return;
    if (reset && employee.password_setup !== 'unissued' && !(await this.confirm.ask({
      title: 'Issue a new temporary password?',
      body: employee.full_name + ' will be signed out on all devices. Their current password will stop working immediately.',
      confirmLabel: 'Issue password',
      danger: true,
    }))) return;
    if (!this.accessOpen() || this.subject()?.id !== employee.id || this.busy()) return;

    this.busy.set(true);
    this.accessError.set(null);

    this.employeesApi.issuePassword(employee.id, reset).subscribe({
      next: ({ employee: updated, credentials }) => {
        this.busy.set(false);
        this.subject.set(updated);
        this.accountForm.controls.role.setValue(updated.role ?? 'driver');
        this.accessNotice.set(null);
        this.credentials.set(credentials);
        this.list.refresh();
        this.refreshOverview();
        this.loadModules(updated);
      },
      error: (error: HttpErrorResponse) => {
        this.busy.set(false);
        this.accessError.set(this.messageFor(error));
      },
    });
  }

  protected toggleModule(key: string): void {
    const next = new Set(this.picked());
    next.has(key) ? next.delete(key) : next.add(key);
    this.picked.set(next);
  }

  protected readonly isPicked = (key: string) => this.picked().has(key);

  protected readonly allPicked = computed(() => {
    const state = this.moduleState();

    return state !== null && state.available.every((m) => this.picked().has(m.key));
  });

  protected saveModules(): void {
    const employee = this.subject();
    const state = this.moduleState();

    if (!employee || !state) return;

    this.busy.set(true);
    this.accessError.set(null);
    this.accessNotice.set(null);

    const modules = this.allPicked() ? [] : [...this.picked()];

    this.employeesApi.assignModules(employee.id, modules).subscribe({
      next: (result) => {
        this.busy.set(false);
        this.moduleState.set(result.state);
        this.accessNotice.set(
          result.rejected.length > 0
            ? `Not assigned: ${result.rejected.join(', ')}. This role has no permission for those modules, so a link to them would only fail on click.`
            : 'Saved.',
        );
      },
      error: (error: HttpErrorResponse) => {
        this.busy.set(false);
        this.accessError.set(this.messageFor(error));
      },
    });
  }

  private messageFor(error: HttpErrorResponse): string {
    const errors = error.error?.errors as Record<string, string[]> | undefined;

    if (error.status === 422 && errors) {
      return Object.values(errors)[0]?.[0] ?? 'Check the details and try again.';
    }

    return error.error?.message ?? 'Could not do that. Check the connection and try again.';
  }


  protected readonly initials = (employee: Employee): string =>
    `${employee.first_name.charAt(0)}${employee.last_name.charAt(0)}`.toUpperCase();

  protected readonly missingContributions = (employee: Employee): string =>
    [
      employee.sss_enrolled ? null : 'SSS',
      employee.philhealth_enrolled ? null : 'PhilHealth',
      employee.pagibig_enrolled ? null : 'Pag-IBIG',
    ]
      .filter((agency) => agency !== null)
      .join(', ');

  private matchesSearch(fields: (string | null | undefined)[]): boolean {
    const text = fields.join(' ').toLowerCase();
    return this.searchTerms().every((term) => text.includes(term));
  }
}
