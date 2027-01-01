import { Injectable, inject } from '@angular/core';
import { Observable, map } from 'rxjs';

import { ApiService } from '../shared/api.service';
import { FundRelease, PaymentFunding } from '../../models/finance/cash-flow-source.model';
import {
  CrewCutoffDeduction,
  CrewTripRecord,
  CutoffRequestStatus,
  EmployeePayComponent,
  EmployeePayComponentPayload,
  PayComponent,
  PayComponentPayload,
  PayPeriodOption,
  PayRun,
  PayRunLinePayload,
  PayRunPayload,
  PayrollCutoffRequest,
  PayrollCutoffRequestPayload,
  PayrollDeductionSettings,
  PayrollScope,
  StoreCredit,
  StoreCreditEmployee,
  StoreCreditPayload,
  StoreCreditState,
} from '../../models/hr/payroll.model';
import { Envelope, ListQuery } from '../../models/shared/envelope.model';

export interface PayrollFundRequest {
  id: string;
  employee: { first_name: string; last_name: string } | null;
  requester: { name: string };
  kind: 'loan' | 'cash_advance';
  amount_cents: number;
  status: 'pending' | 'approved';
  rate_bp: number | null;
  note: string | null;
  loan_term: number | null;
}

export interface PayrollLoanRequest {
  status: 'pending' | 'configured' | 'issued';
  total_cents: number;
  installments: { end: string; amount_cents: number; remaining_cents: number }[];
  id: string;
  run_id: string;
  name: string;
  reference: string;
  period: string;
  principal_cents: number;
  mart_cents: number;
  mart_through: string;
}

export interface PayrollQuery extends ListQuery {
  scope?: PayrollScope;
  status?: string;
  from?: string;
  to?: string;
}

export interface CashAdvanceEmployee {
  employee_id: string;
  employee_no: string | null;
  name: string;
  role_label: string;
}

@Injectable({ providedIn: 'root' })
export class PayrollService {
  private readonly api = inject(ApiService);

  list(query?: PayrollQuery): Observable<Envelope<PayRun[]>> {
    return this.api.envelope<PayRun[]>('payroll', query);
  }

  periods(month?: string, scope?: PayrollScope): Observable<Envelope<PayPeriodOption[]>> {
    const query: PayrollQuery = { month, scope };
    return this.api.envelope<PayPeriodOption[]>('payroll/periods', query);
  }

  cashAdvanceEmployees(): Observable<CashAdvanceEmployee[]> {
    return this.api.get<CashAdvanceEmployee[]>('payroll/cash-advances/employees');
  }

  deductionSettings(): Observable<PayrollDeductionSettings> {
    return this.api.get<PayrollDeductionSettings>('payroll/deduction-settings');
  }

  developerDeductionSettings(): Observable<PayrollDeductionSettings> {
    return this.api.get<PayrollDeductionSettings>('automation/payroll-deduction-settings');
  }

  saveDeductionSettings(settings: PayrollDeductionSettings): Observable<PayrollDeductionSettings> {
    return this.api.put<PayrollDeductionSettings>('automation/payroll-deduction-settings', settings);
  }

  cashAdvances(from: string, to: string): Observable<CrewCutoffDeduction[]> {
    return this.api.get<CrewCutoffDeduction[]>('payroll/cash-advances', { from, to });
  }

  loans(from: string, to: string): Observable<CrewCutoffDeduction[]> {
    return this.api.get<CrewCutoffDeduction[]>('payroll/loans', { from, to });
  }

  recordCashAdvance(employeeId: string, data: Pick<CrewCutoffDeduction, 'amount_cents' | 'note'> & { from: string; to: string }): Observable<CrewCutoffDeduction> {
    return this.api.post<CrewCutoffDeduction>(`payroll/cash-advances/${employeeId}`, data);
  }

  find(id: string): Observable<PayRun> {
    return this.api.get<PayRun>(`payroll/${id}`);
  }

  create(payload: PayRunPayload): Observable<PayRun> {
    return this.api.post<PayRun>('payroll', payload);
  }

  rebuild(id: string): Observable<PayRun> {
    return this.api.post<PayRun>(`payroll/${id}/rebuild`, {});
  }

  crewTripHistory(lineId: string): Observable<CrewTripRecord[]> {
    return this.api.get<CrewTripRecord[]>(`payroll/lines/${lineId}/trip-history`);
  }

  fundRequests(kind: string) {
    return this.api.get<PayrollFundRequest[]>('payroll/fund-requests', { kind });
  }

  requestFunds(employeeId: string, data: { kind: string; amount_cents: number; note: string | null; loan_term?: number | null; expected_rate_bp?: number }) {
    return this.api.post<PayrollFundRequest>('payroll/fund-requests/employees/' + employeeId, data);
  }

  disburseFunds(id: string, from: string, to: string, payment: FundRelease) {
    return this.api.postVoid('payroll/fund-requests/' + id + '/disburse', { from, to, ...payment });
  }

  loanRequests() {
    return this.api.get<PayrollLoanRequest[]>('payroll/loans/requests');
  }

  requestCrewTerms(id: string, line: string, details?: { term: number; principal_cents: number }) {
    return this.api.post<PayRun>(`payroll/${id}/lines/${line}/loan-request`, details ?? {});
  }

  refreshStoreDeductions(id: string): Observable<PayRun> {
    return this.api.post<PayRun>(`payroll/${id}/refresh-store-deductions`, {});
  }

  adjustLine(id: string, lineId: string, payload: PayRunLinePayload): Observable<PayRun> {
    return this.api.patch<PayRun>(`payroll/${id}/lines/${lineId}`, payload);
  }

  addDeduction(
    id: string,
    lineId: string,
    payload: { pay_component_id?: string | null; name?: string | null; amount_cents: number },
  ): Observable<PayRun> {
    return this.api.post<PayRun>(`payroll/${id}/lines/${lineId}/deductions`, payload);
  }

  removeDeduction(id: string, lineId: string, componentId: string): Observable<PayRun> {
    return this.api.deleteItem<PayRun>(`payroll/${id}/lines/${lineId}/deductions/${componentId}`);
  }

  approve(id: string, expectedNetCents: number): Observable<PayRun> {
    return this.api.post<PayRun>(`payroll/${id}/approve`, { expected_net_cents: expectedNetCents });
  }

  pay(id: string, funding: PaymentFunding): Observable<PayRun> {
    return this.api.post<PayRun>(`payroll/${id}/pay`, funding);
  }

  pdf(id: string, lineId?: string, role?: string): Observable<Blob> {
    const query = lineId ? `?line=${encodeURIComponent(lineId)}` : role ? `?role=${encodeURIComponent(role)}` : '';

    return this.api.blob(`payroll/${id}/document.pdf${query}`);
  }

  nextRemittanceNo(on?: string): Observable<string> {
    return this.api
      .get<{ remittance_no: string }>(
        'payroll/remittance-number',
        on ? ({ on } as never) : undefined,
      )
      .pipe(map((row) => row.remittance_no));
  }

  remit(
    id: string,
    payload: PaymentFunding & { remitted_on: string; reference?: string | null },
  ): Observable<PayRun> {
    return this.api.post<PayRun>(`payroll/${id}/remit`, payload);
  }

  remove(id: string): Observable<void> {
    return this.api.delete(`payroll/${id}`);
  }
}

@Injectable({ providedIn: 'root' })
export class PayComponentService {
  private readonly api = inject(ApiService);

  list(activeOnly = false): Observable<Envelope<PayComponent[]>> {
    return this.api.envelope<PayComponent[]>(
      'payroll/components',
      activeOnly ? { active: 1 } : undefined,
    );
  }

  create(payload: PayComponentPayload): Observable<PayComponent> {
    return this.api.post<PayComponent>('payroll/components', payload);
  }

  update(id: string, payload: PayComponentPayload): Observable<PayComponent> {
    return this.api.patch<PayComponent>(`payroll/components/${id}`, payload);
  }

  remove(id: string): Observable<{ retired: PayComponent | null; reason: string | null }> {
    return this.api.deleteEnvelope<PayComponent>(`payroll/components/${id}`).pipe(
      map((envelope) => ({
        retired: envelope?.data ?? null,
        reason: (envelope?.meta?.['reason'] as string | undefined) ?? null,
      })),
    );
  }

  assignmentsFor(employeeId: string): Observable<Envelope<EmployeePayComponent[]>> {
    return this.api.envelope<EmployeePayComponent[]>(`employees/${employeeId}/pay-components`);
  }

  assign(payload: EmployeePayComponentPayload): Observable<EmployeePayComponent> {
    return this.api.post<EmployeePayComponent>('payroll/assignments', payload);
  }

  updateAssignment(
    id: string,
    payload: EmployeePayComponentPayload,
  ): Observable<EmployeePayComponent> {
    return this.api.patch<EmployeePayComponent>(`payroll/assignments/${id}`, payload);
  }

  unassign(id: string): Observable<void> {
    return this.api.delete(`payroll/assignments/${id}`);
  }
}

@Injectable({ providedIn: 'root' })
export class PayrollCutoffRequestService {
  private readonly api = inject(ApiService);

  list(status?: CutoffRequestStatus): Observable<Envelope<PayrollCutoffRequest[]>> {
    return this.api.envelope<PayrollCutoffRequest[]>(
      'payroll/cutoff-requests',
      status === undefined ? undefined : { status },
    );
  }

  pending(): Observable<PayrollCutoffRequest | null> {
    return this.api
      .get<PayrollCutoffRequest | PayrollCutoffRequest[]>('payroll/cutoff-requests/pending')
      .pipe(map((data) => (Array.isArray(data) ? null : data)));
  }

  file(payload: PayrollCutoffRequestPayload): Observable<PayrollCutoffRequest> {
    return this.api.post<PayrollCutoffRequest>('payroll/cutoff-requests', payload);
  }

  approve(id: string, note?: string): Observable<PayrollCutoffRequest> {
    return this.api.post<PayrollCutoffRequest>(`payroll/cutoff-requests/${id}/approve`, {
      ...(note ? { note } : {}),
    });
  }

  decline(id: string, note?: string): Observable<PayrollCutoffRequest> {
    return this.api.post<PayrollCutoffRequest>(`payroll/cutoff-requests/${id}/decline`, {
      ...(note ? { note } : {}),
    });
  }

  withdraw(id: string): Observable<PayrollCutoffRequest> {
    return this.api.deleteItem<PayrollCutoffRequest>(`payroll/cutoff-requests/${id}`);
  }
}

@Injectable({ providedIn: 'root' })
export class StoreCreditService {
  private readonly api = inject(ApiService);

  employees(query: ListQuery): Observable<Envelope<StoreCreditEmployee[]>> {
    return this.api.envelope<StoreCreditEmployee[]>('payroll/store-credits/employees', query);
  }

  forEmployee(employeeId: string): Observable<StoreCreditState> {
    return this.api.envelope<StoreCredit[]>(`payroll/store-credits/employees/${employeeId}`).pipe(
      map((envelope) => ({
        rows: envelope.data,
        balance_cents: Number(envelope.meta?.['balance_cents'] ?? 0),
        mart_loan_term: envelope.meta?.['mart_loan_term'] as StoreCreditState['mart_loan_term'],
        crew_loan_term: envelope.meta?.['crew_loan_term'] as StoreCreditState['crew_loan_term'],
        debt_transactions: envelope.meta?.['debt_transactions'] as StoreCreditState['debt_transactions'],
        mart_loan_transitions: envelope.meta?.['mart_loan_transitions'] as StoreCreditState['mart_loan_transitions'],
      })),
    );
  }

  add(employeeId: string, payload: StoreCreditPayload): Observable<StoreCredit> {
    return this.api.post<StoreCredit>(`payroll/store-credits/employees/${employeeId}`, payload);
  }

  remove(id: string): Observable<void> {
    return this.api.delete(`payroll/store-credits/${id}`);
  }
}
