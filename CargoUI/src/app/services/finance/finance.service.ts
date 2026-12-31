import { HttpResponse } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable, tap } from 'rxjs';
import { saveDownload } from '../../shared/save-file';

import { BudgetDecision, BudgetRequisition, BudgetRequisitionPayload } from '../../models/finance/budget-requisition.model';
import { TreasuryDashboard } from '../../models/finance/cash-flow-source.model';
import {
  OwnerCutoffSettlePayload,
  OwnerStatement,
  OwnerTransaction,
  Payables,
  PayableHistoryRow,
  SubcontractorRate,
  TruckPayablesCutoff,
} from '../../models/finance/payables.model';
import { WalletEntry } from '../../models/trucker/trucker.model';
import { ApiService } from '../shared/api.service';
import {
  DateRange,
  ExpenseLines,
  LedgerEntry,
  LedgerEntryPayload,
  PeriodRollup,
  QuarterKey,
  ReceivableLines,
  Truck,
  TruckReport,
  TruckReportPeriod,
} from '../../models/finance/finance.model';
import { Granularity, SalesReport } from '../../models/finance/sales.model';
import { Envelope, ListQuery } from '../../models/shared/envelope.model';

@Injectable({ providedIn: 'root' })
export class FinanceService {
  private readonly api = inject(ApiService);

  treasuryDashboard(): Observable<TreasuryDashboard> {
    return this.api.get<TreasuryDashboard>('finance/treasury-dashboard');
  }

  financeDiscordLink(): Observable<{ code: string }> {
    return this.api.post<{ code: string }>('finance/treasury-dashboard/discord-link', {});
  }

  budgetRequisitions(view: 'requests' | 'approvals', query: ListQuery): Observable<Envelope<BudgetRequisition[]>> {
    const path = view === 'approvals' ? 'finance/budget-requisitions/approvals' : 'finance/budget-requisitions';
    return this.api.envelope<BudgetRequisition[]>(path, query);
  }

  requestBudget(payload: BudgetRequisitionPayload): Observable<BudgetRequisition> {
    return this.api.post<BudgetRequisition>('finance/budget-requisitions', payload);
  }

  reapplyBudget(id: string, payload: BudgetRequisitionPayload): Observable<BudgetRequisition> {
    return this.api.post<BudgetRequisition>(`finance/budget-requisitions/${id}/reapply`, payload);
  }

  decidePayrollRequest(id: string, status: BudgetDecision): Observable<void> {
    return this.api.postVoid('me/cash-advances/' + id + '/decision', { status });
  }

  recordBudgetReceipt(id: string, reference: string | null): Observable<void> {
    const path = 'finance/budget-requisitions/' + id;
    return reference === null ? this.api.postVoid(path + '/receive')
      : this.api.postVoid(path + '/receipt-reference', { payment_reference: reference });
  }

  decideBudget(id: string, status: BudgetDecision, note: string | null): Observable<BudgetRequisition> {
    return this.api.post<BudgetRequisition>(`finance/budget-requisitions/${id}/decision`, { status, note });
  }

  budgetDiscordLink(): Observable<{ code: string }> {
    return this.api.post<{ code: string }>('finance/budget-requisitions/discord-link', {});
  }

  trucks(): Observable<Truck[]> {
    return this.api.get<Truck[]>('finance/trucks');
  }

  createTruck(payload: {
    label: string;
    plate?: string | null;
    vehicle_id?: string | null;
  }): Observable<Truck> {
    return this.api.post<Truck>('finance/trucks', payload);
  }

  updateTruck(id: string, payload: Partial<Truck>): Observable<Truck> {
    return this.api.patch<Truck>(`finance/trucks/${id}`, payload);
  }

  removeTruck(id: string): Observable<void> {
    return this.api.delete(`finance/trucks/${id}`);
  }

  routes(): Observable<string[]> {
    return this.api.get<string[]>('finance/routes');
  }

  ledger(query?: ListQuery): Observable<Envelope<LedgerEntry[]>> {
    return this.api.envelope<LedgerEntry[]>('ledger', query);
  }

  create(payload: LedgerEntryPayload): Observable<LedgerEntry> {
    return this.api.post<LedgerEntry>('ledger', payload);
  }

  update(id: string, payload: Partial<LedgerEntryPayload>): Observable<LedgerEntry> {
    return this.api.patch<LedgerEntry>(`ledger/${id}`, payload);
  }

  remove(id: string): Observable<void> {
    return this.api.delete(`ledger/${id}`);
  }

  profitability(range?: { from: string; to: string }): Observable<PeriodRollup> {
    return this.api.get<PeriodRollup>('finance/profitability', range);
  }

  downloadSettlement(id: string): Observable<HttpResponse<Blob>> {
    return this.api.blobResponse(`finance/payables/settlements/${id}/documents.pdf`).pipe(
      tap(response => {
        if (!response.body?.size) throw new Error('Settlement PDF is empty.');
        saveDownload(response, `SOA-${id}.pdf`);
      }),
    );
  }

  payablesHistory(month: string): Observable<PayableHistoryRow[]> {
    return this.api.get<PayableHistoryRow[]>('finance/payables/history', { month });
  }

  payables(): Observable<Payables> {
    return this.api.get<Payables>('finance/payables');
  }

  truckPayables(date?: string, basis?: 'owner' | 'payroll' | 'subcontracted'): Observable<TruckPayablesCutoff> {
    return this.api.get<TruckPayablesCutoff>('finance/payables/trucks', { date, basis });
  }

  subcontractorRates(): Observable<SubcontractorRate[]> {
    return this.api.get<SubcontractorRate[]>('finance/payables/subcontractor-rates');
  }

  updateSubcontractorRate(id: string, share_bp: number): Observable<SubcontractorRate> {
    return this.api.patch<SubcontractorRate>(`finance/payables/subcontractor-rates/${id}`, { share_bp });
  }

  ownerPayables(
    query: { from?: string; to?: string; trucker?: string } = {},
  ): Observable<OwnerStatement> {
    return this.api.get<OwnerStatement>('finance/payables/owners', query);
  }

  ownerHistory(truckerId: string): Observable<OwnerTransaction[]> {
    return this.api.get<OwnerTransaction[]>(`finance/payables/owners/${truckerId}/history`);
  }

  ownerStatementPdf(truckerId: string, from: string, to: string): Observable<HttpResponse<Blob>> {
    return this.api.blobResponse(`finance/payables/owners/${truckerId}/statement.pdf`, { from, to });
  }

  settleOwnerCutoff(truckerId: string, payload: OwnerCutoffSettlePayload): Observable<WalletEntry> {
    return this.api.post<WalletEntry>(`finance/payables/owners/${truckerId}/settle`, payload);
  }

  sales(granularity: Granularity, range?: { from: string; to: string }): Observable<SalesReport> {
    return this.api.get<SalesReport>('finance/sales', { granularity, ...range });
  }

  summary(quarter?: QuarterKey, year?: number): Observable<Envelope<PeriodRollup>> {
    const params = new URLSearchParams();
    if (quarter) params.set('quarter', quarter);
    if (year) params.set('year', String(year));

    const query = params.toString();

    return this.api.envelope<PeriodRollup>(
      query === '' ? 'finance/summary' : `finance/summary?${query}`,
    );
  }

  expenseLines(range: DateRange): Observable<ExpenseLines> {
    return this.api.get<ExpenseLines>('finance/expense-lines', { ...range });
  }

  truckReport(period: TruckReportPeriod, date: string): Observable<TruckReport> {
    return this.api.get<TruckReport>('finance/truck-report', { period, date });
  }

  receivableLines(asOf: string): Observable<ReceivableLines> {
    return this.api.get<ReceivableLines>('finance/receivable-lines', { as_of: asOf });
  }
}
